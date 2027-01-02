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
use FOG\Base\FOGManagerController;
use FOG\Items\BootPin;
use FOG\Items\HostFirmware;
use FOG\TaskHandling\FosScreen;
use FOG\Util\ImageGenerations;
use FOG\Util\ImageIntegrity;
use FOG\Util\StoredSecret;
use FOG\Util\TokenIssueForm;
use FOG\Webhook\Endpoints;
use FOG\Webhook\EventBody;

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
    public const BIOS_PROFILE_SCHEMAS = [
        'BiosProfileProvider',
        'BiosProfileMode',
        'BiosProfileStatus',
        'BiosProfileSettingStatus',
        'BiosProfileChange',
        'BiosProfileRename',
        'BiosProfileValue',
        'BiosProfileDesiredValue',
        'BiosProfileObservationProviderTarget',
        'BiosProfileRevisionProfileTarget',
        'BiosProfileRevisionProfile',
        'BiosProfileRevision',
        'BiosProfileCatalog',
        'BiosProfileCatalogProfile',
        'BiosProfileCatalogObservation',
        'BiosProfileObservationPage',
        'BiosProfileObservationProvider',
        'BiosProfileCapability',
        'BiosProfileCapabilityType',
        'BiosProfileCapabilityAccess',
        'BiosProfileSaved',
        'BiosProfileTaskResult',
        'BiosProfileTaskSettingResult',
    ];

    /**
     * The keywords whose keys are names, so a key such as `type` in them is no
     * keyword.
     */
    const NAME_MAPS = ['properties', 'schemas', 'parameters', 'headers', 'paths', 'responses', 'content'];
    /**
     * The largest value of an int32.
     */
    const INT32_MAX = 2147483647;
    /**
     * The description of each tag, by resource group.
     */
    const TAGS = [
        'meta' => 'This document.',
        'server' => 'Settings, plugins, event names, history and facts about the server.',
        'tasks' => 'Imaging and other tasks, their schedules and their multicast sessions.',
        'groups' => 'Groups of hosts and the tasks they start.',
        'hosts' => 'Hosts, their hardware inventory and the data recorded for each one.',
        'remote-export' => 'Source-owned objects for Remote FOG peers.',
        'images' => 'Disk images, their types, generations and integrity checks.',
        'snapins' => 'Snapins, their assignments and their jobs.',
        'printers' => 'Printers and the hosts that use them.',
        'modules' => 'Client modules and where they are turned on.',
        'storage' => 'Storage groups, storage nodes and sync paths.',
        'software' => 'Software packages, bundles and their assignments.',
        'hardware' => 'Hardware manufacturers, models and the rules that match them.',
        'users' => 'Users, user groups, roles, sites and sign-in tracking.',
        'boot' => 'Boot menu entries, boot PINs, key sequences and registration profiles.',
        'agents' => 'The sign-up of agents: the tokens that approve it and the requests that wait.',
        'webhooks' => 'Webhook endpoints and their deliveries.',
        'plugins' => 'Resources that installed plugins add.',
    ];
    /**
     * What an enum of values the server writes says about itself.
     */
    const OPEN = 'The list is open: a newer server or a plugin can answer a value that '
        . 'is not here, so a client must accept it.';
    /**
     * A value for each field with a pattern, which a generator cannot make.
     */
    const EXAMPLES = ['host' => ['name' => 'lab-pc-01']];
    /**
     * What a field says in v2. For a field of V2Entity::NAMED, v1 describes
     * the stored text in OpenAPI, by the same field name: change both.
     */
    const TEXTS = [
        'hardwaremodel' => [
            'firmwarePolicy' => 'The firmware policy of the model. It only tightens. A host gets the '
                . 'stricter of this value and the FOG_FIRMWARE_APPROVAL setting, compared as off, then '
                . 'required, then none. `inherit` uses the setting. `none` lets the host take inventory '
                . 'and flashes nothing. A value that is looser than the setting has no effect while the '
                . 'setting is stricter. An excluded release is never allowed. A change needs the '
                . 'firmware.approve permission as well as hardwaremodel.edit (or .create); without it '
                . 'the answer is a 403.',
            'shutdown' => 'Shut down after deploy. It applies to Deploy by Hardware Model on the boot '
                . 'menu only, not to the tasks of registered hosts.',
            'ipxeDriver' => 'Use the network driver of iPXE. The boot menu loads ipxe.efi before it goes '
                . 'on, for a computer whose screen stays black after init.xz at a network boot. UEFI '
                . 'computers only. It applies to registered and unregistered computers of the model.',
        ],
        'image' => [
            'engine' => 'The imaging engine of the image. It is set when the image is created, and an image '
                . 'created without it uses partclone. A PUT or a PATCH that names a different engine is '
                . 'refused with a 400. The action change-engine changes it. An image with data needs '
                . '`deleteData` in that request, which deletes the data first. A wim '
                . 'image is captured and deployed through WinPE. A task for it that is made through the '
                . 'API is only a unicast deploy or capture of a registered host, with no firmware-first '
                . 'step. An unregistered computer deploys it from the boot menu, with a login or a boot '
                . 'PIN.',
        ],
        'plugin' => [
            'icon' => 'The icon the plugin declares: Font Awesome classes, such as `fas fa-plug fa-fw`, or the '
                . 'address of an image. It is null when there is none.',
        ],
        'regprofile' => [
            'shutdown' => 'Shutdown after deployment. The computer powers off when the deploy task that this '
                . 'profile makes is complete. It has no effect when `deploy` is off. The host and its later '
                . 'tasks do not change.',
        ],
        'task' => [
            'imageId' => 'The image that was deployed, also when it uses the WIM file of another image.',
            'diskSelect' => 'Whether the person at the client chooses the disk of a deploy. 0 is off. 1 always '
                . 'asks. 2 asks only when more than one disk fits.',
        ],
        'webhookendpoint' => [
            'apiVersion' => 'The version of the event bodies this webhook gets. `v2` is the bodies '
                . 'of this document, and what POST /webhooks gives a new webhook. `v1` is the bodies '
                . 'that the version 1 document describes, and what a webhook made in the web page or '
                . 'with version 1 has. A change applies from the next pass of the webhook sender.',
        ],
        'agentenrolltoken' => [
            'uses' => 'How many more agents the token approves. null is no limit, and 0 is none. A '
                . 'create that leaves it out makes a token for one agent.',
            'expiresTime' => 'When the token ends. A create takes a time in the future only.',
        ],
        'bootpin' => [
            'expiresTime' => 'When the PIN ends.',
        ],
    ];
    /**
     * What a create that answers a secret says: what to do when the answer is
     * lost (ADR 0050).
     */
    const ISSUES = [
        'webhookendpoint' => 'If the answer is lost and the request had no Idempotency-Key, find the webhook in GET /webhooks by '
            . 'its url, delete it and make it again.',
        'bootpin' => 'It makes a PIN that starts one image or joins one multicast session at the boot menu. '
            . 'If the answer is lost and the request had no Idempotency-Key, revoke the PIN on the Boot PINs page of the web interface, or let it end. '
            . 'No operation lists the PINs. The caller also needs the permission of the task type: `tasktype.1` for an '
            . 'image and `tasktype.8` for a session.',
        'agentenrolltoken' => 'An agent that sends the token at its sign-up needs no approval. If the answer is '
            . 'lost and the request had no Idempotency-Key, find the token in GET /agent-tokens by its name, delete it and make it again.',
    ];
    /**
     * What an operation that writes a task type says. The scope depends on the
     * body, so `security` cannot name it.
     */
    const TASK_TYPE_TEXT = 'The caller also needs the permission of the task type, `tasktype.` and its id: '
        . '`tasktype.1` for a deploy. A change of the type needs the old and the new one. An OAuth token needs it as a scope.';
    /**
     * What an operation that changes a task type itself says (#4216).
     */
    const EVERY_TASK_TYPE_TEXT = 'The caller also needs `tasktype.*`. A list of single task types is not enough. '
        . 'An OAuth token needs it as a scope.';
    /**
     * What every operation that answers a secret says.
     */
    const SECRET_TEXT = ' No other operation answers this secret. Send an Idempotency-Key: the same request with '
        . 'the same key gets the same secret again for 24 hours, and only for the same user or OAuth client with the '
        . 'same scopes, permissions and sites. After a change of one of them, or when the object was deleted, the key answers 422. The server keeps the '
        . 'answer encrypted. A repeat can get a replayed 5xx, or a 409 that does not end. Then the secret has possibly '
        . 'changed, and its value is lost. Read the object, then make a new secret with a new key.';
    /**
     * What the Remote FOG export says about the records of a class that it
     * leaves out (ADR 0055, D10).
     */
    const PEER_EXPORT_TEXT = [
        'host' => ' A host that waits for approval is not here.',
        'macaddressassociation' => ' The addresses of a host that waits for approval are not here. An address that '
            . 'waits for approval on an approved host is here, with pending set to true.',
        'inventory' => ' The inventory of a host that waits for approval is not here. The inventory that this server '
            . 'collects for a host it pulled from another server is here only with observations=1. The same is true for '
            . 'a host of this server whose last report did not have every hardware field. Hardware that another '
            . 'server collected is never here.',
    ];
    /**
     * What each secret is, by the class that has it.
     */
    const SECRET_TEXTS = [
        'webhookendpoint' => 'The signing secret of the webhook. It is shown once, in this answer only.',
        'bootpin' => 'The PIN. It is shown once, in this answer only.',
        'agentenrolltoken' => 'The token. It is shown once, in this answer only.',
    ];
    /**
     * The format of every text that is a secret: a client hides it.
     */
    const SECRET_FORMAT = 'password';
    /**
     * What each event body says about the webhooks that get another one.
     */
    const V1_BODY = ' This is the body for a webhook with `apiVersion: v2`. A webhook with '
        . '`apiVersion: v1` gets the body that the version 1 document describes.';
    /**
     * A value for the MAC pattern (V2Entity::MAC_PATTERN).
     */
    const MAC_EXAMPLE = '00:11:22:aa:bb:cc';
    /**
     * What a create-only field of a write body says.
     */
    const CREATE_ONLY_TEXT = 'It is set on create. A later write may leave it out, or send the stored value.';
    /**
     * What an object schema says about `required`.
     */
    const EVERY_PROPERTY = 'Without the `fields` parameter the answer holds every property.';
    /**
     * The document.
     *
     * The display form is the 3.0.3 spelling, for Swagger UI: see
     * OpenAPI::OAS_VERSION for what a 3.1 document costs it.
     *
     * @param bool $forDisplay Use the 3.0.3 form, with no `webhooks`.
     *
     * @return array
     */
    public static function document(bool $forDisplay = false)
    {
        $paths = [];
        $schemas = self::_sharedSchemas();
        $tags = [];
        foreach (V2Routes::all() as $route) {
            $paths[$route['path']][strtolower($route['method'])] = self::_operation($route, $schemas);
            $tags[$route['group']] = ['name' => $route['group'], 'description' => self::TAGS[$route['group']]];
            if ('list' === $route['op']) {
                self::_classSchemas($route['class'], $schemas);
            }
            if ('liveList' === $route['op']) {
                self::_liveSchemas($route['route'], $schemas);
            }
        }
        $schemas += self::_bootPinSchemas();
        $webhooks = self::_webhooks($schemas);
        $schemas = self::_openAnswers($schemas, $paths, $webhooks);
        ksort($schemas);

        $doc = [
            'openapi' => OpenAPI::OAS_VERSION_V1,
            'info' => [
                'title' => 'FOG Project API',
                'version' => '2.0.0',
                'x-fog-stability' => ApiVersion::V2_STABILITY,
                'x-fog-version' => defined('FOG_VERSION') ? FOG_VERSION : 'unknown',
                'description' => 'Version 2 of the FOG API. It is '
                    . 'stable: it changes by additions. A client must '
                    . 'accept a field, and a value of an enum, that it does '
                    . 'not know. The release notes name each bug fix that '
                    . 'changes an answer. Version 1 stays supported.',
                'contact' => ['name' => 'FOG Project', 'url' => 'https://fogproject.org'],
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
            'webhooks' => $webhooks,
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
                                'tokenUrl' => OpenAPI::tokenUrl(),
                                // Never [] in the JSON: it is a map.
                                'scopes' => (object)self::_scopes(),
                            ],
                        ],
                    ],
                ],
                'parameters' => self::_parameters(),
                'headers' => self::_headers(),
                'schemas' => $schemas,
            ],
        ];
        if (!$forDisplay) {
            return self::_integerFormats(OpenAPI::to31($doc));
        }
        $doc['openapi'] = OpenAPI::OAS_VERSION;
        unset($doc['webhooks'], $doc['info']['license']['identifier']);

        return self::_integerFormats(self::_to30($doc));
    }
    /**
     * Gives each integer that has no `format` one: int32 when its values fit
     * 32 bits, and int64 for the others.
     *
     * It runs on the finished document. A format on one arm of a oneOf would
     * stop OpenAPI::to31() from making one list of types of it.
     *
     * @param array $node  The document, or a part of it.
     * @param bool  $named Whether the keys are names, as in _to30().
     *
     * @return array
     */
    private static function _integerFormats(array $node, bool $named = false)
    {
        foreach ($node as $key => $value) {
            if (is_array($value) && ($named || !self::_isData($key))) {
                $node[$key] = self::_integerFormats($value, !$named && in_array($key, self::NAME_MAPS, true));
            }
        }
        if (!$named && !isset($node['format']) && in_array('integer', (array)($node['type'] ?? []), true)) {
            $values = array_filter($node['enum'] ?? [$node['const'] ?? $node['maximum'] ?? PHP_INT_MAX], 'is_int');
            $node['format'] = $values && max($values) <= self::INT32_MAX ? 'int32' : 'int64';
        }

        return $node;
    }
    /**
     * Whether a keyword of a schema holds data, not schemas.
     *
     * @param int|string $key The keyword.
     *
     * @return bool
     */
    private static function _isData($key)
    {
        return in_array($key, ['enum', 'example', 'examples', 'default'], true) || 0 === strpos((string)$key, 'x-');
    }
    /**
     * Gives each schema of a document its OpenAPI 3.0 form.
     *
     * The generator writes 3.0, `nullable` included, but for `const` and the
     * keywords beside a $ref, which 3.0 ignores.
     *
     * @param array $node  The document, or a part of it.
     * @param bool  $named Whether the keys are names (of properties, schemas
     *                     or headers), so a key such as `type` is no keyword.
     *
     * @return array
     */
    private static function _to30(array $node, bool $named = false)
    {
        foreach ($node as $key => $value) {
            if (!is_array($value)) {
                continue;
            }
            if (!$named && self::_isData($key)) {
                continue;
            }
            $node[$key] = self::_to30($value, !$named && in_array($key, self::NAME_MAPS, true));
        }
        if ($named) {
            return $node;
        }
        if ('deepObject' === ($node['style'] ?? null)) {
            // Without an example, Swagger UI fills in a made-up value for each
            // filter, and a try of a list then finds nothing.
            $node['example'] = (object)[];
        }
        if (array_key_exists('const', $node)) {
            $node['enum'] = [$node['const']];
            unset($node['const']);
        }
        if (isset($node['$ref']) && 1 < count($node)) {
            $node['allOf'] = [['$ref' => $node['$ref']]];
            unset($node['$ref']);
        }

        return $node;
    }
    /**
     * Every scope an OAuth client can hold, with what it allows. The list of
     * the version 1 document and of the web interface (ADR 0054 D8).
     *
     * @return array scope => text
     */
    private static function _scopes()
    {
        $scopes = [];
        foreach (TokenIssueForm::clientScopeChoices() as $scope) {
            list($node, $action) = (array)Authorization::splitPermission($scope);
            $scopes[$scope] = '*' === $action
                ? 'Every permission of ' . $node . '.'
                : 'The ' . $scope . ' permission.';
        }

        return $scopes;
    }
    /**
     * Who can call an operation: a personal token, or an OAuth token with every
     * scope it names. A client can never hold some permissions (ADR 0054 D3),
     * so an operation that needs one names the personal token only.
     *
     * A personal token that has a scope list needs the same scopes.
     *
     * @param array $route An entry of V2Routes::all().
     *
     * @return array
     */
    private static function _security(array $route)
    {
        $needed = [
            Authorization::resolveApiPermission($route['route'], $route['class']),
            Authorization::tokenScopeFor($route['route']),
            // V2PeerExport::read() asks for it: a membership names a host.
            'peerExport' === $route['op'] && 'groupassociation' === $route['class'] ? 'host.view' : null,
            // RouteImages asks for it: imageWimEdition() reads the file, and
            // imageEngineRetry() changes the engine.
            in_array($route['op'], ['createWimEdition', 'retryEngineChange'], true) ? 'image.edit' : null,
        ];
        $needed = array_values(array_unique(array_filter($needed)));
        $security = [['bearerAuth' => []]];
        if ([] === array_diff($needed, TokenIssueForm::clientScopeChoices())) {
            $security[] = ['clientCredentials' => $needed];
        }

        return $security;
    }
    /**
     * One operation.
     *
     * @param array $route   An entry of V2Routes::all().
     * @param array $schemas The components, which gain the enums it uses.
     *
     * @return array
     */
    private static function _operation(array $route, array &$schemas)
    {
        $class = $route['class'];
        $op = $route['op'];
        $live = 'liveList' === $op ? V2LiveList::LISTS[$route['route']] : null;
        $name = 'peerExport' === $op && 'groupassociation' === $class
            ? 'GroupMembership' : V2Routes::noun($class);
        if (null !== $live) {
            $name = $live['schema'];
        }
        $parameters = [];
        if (false !== strpos($route['path'], '{id}')) {
            $parameters[] = 'Id';
        }
        foreach (['ProfileId', 'RevisionId'] as $parameter) {
            if (strpos($route['path'], '{' . lcfirst($parameter) . '}') !== false) {
                $parameters[] = $parameter;
            }
        }
        if (in_array($op, ['list', 'peerExport', 'liveList', 'listBiosProfileObservations'], true)) {
            array_push($parameters, 'Limit', 'Cursor');
        } elseif ('get' === $op) {
            $parameters[] = 'IfNoneMatch';
        } elseif (in_array($op, ['replace', 'patch', 'delete'], true)) {
            if (V2Routes::hasTag($class)) {
                $parameters[] = 'IfMatch';
            }
        } elseif ('POST' === $route['method']) {
            $parameters[] = 'IdempotencyKey';
        }
        if ('cancel' === $op && 'task' === $class) {
            $parameters[] = 'TaskConfirmation';
        }
        $parameters = array_map(
            static function ($parameter) {
                return ['$ref' => '#/components/parameters/' . $parameter];
            },
            $parameters
        );
        if ('list' === $op || 'get' === $op) {
            $parameters = array_merge($parameters, self::_fieldParameters($class, $op, $schemas));
        }
        if (null !== $live) {
            $parameters = array_merge($parameters, self::_liveParameters($route['route'], $schemas));
        }
        $permission = Authorization::resolveApiPermission($route['route'], $class);
        $operation = [
            'operationId' => self::_operationId($route, $name),
            'summary' => self::_summary($op, $route),
            'tags' => [$route['group']],
            'security' => self::_security($route),
        ];
        if (null !== $permission) {
            $operation['x-fog-permission'] = $permission;
        }
        $tokenScope = Authorization::tokenScopeFor($route['route']);
        if (null !== $tokenScope) {
            $operation['x-fog-token-scope'] = $tokenScope;
        }
        if (isset(V2Routes::ACTIONS[$route['path']])) {
            $operation['description'] = V2Routes::ACTIONS[$route['path']]['why'];
        }
        if (null !== $live) {
            $operation['description'] = $live['description'];
        }
        // Image::assertNoneChanging() (#3643) and assertNoneMoving() (#3128)
        // refuse it.
        if ('delete' === $op && 'image' === $class) {
            $operation['description'] = 'While FOG changes the imaging engine of the image (`dataState` is 2), '
                . 'or moves its files to another storage pool, the answer is a 409 and nothing is deleted.';
        }
        // Image::save() refuses it (#3128).
        if ('image' === $class && in_array($op, ['replace', 'patch'], true)) {
            $operation['description'] = 'While FOG moves the files of the image to another storage pool, '
                . 'another `path` answers a 409 and nothing is written.';
        }
        if ('startTask' === $op
            || (in_array($class, ['task', 'scheduledtask'], true) && in_array($op, ['create', 'replace', 'patch'], true))
        ) {
            $operation['description'] = self::TASK_TYPE_TEXT;
            // Only a group start takes `conflicts` (V2Handler::GROUP_TASK).
            if ('startTask' === $op && 'group' === $class) {
                $operation['description'] .= ' A start with `conflicts` as `replace` also needs `task.task`.';
            }
            if ('scheduledtask' !== $class) {
                $operation['description'] .= ' A task with `firmwareFirst` also needs `tasktype.30`.';
            }
        }
        if ('tasktype' === $class && in_array($op, ['create', 'replace', 'patch', 'delete'], true)) {
            $operation['description'] = self::EVERY_TASK_TYPE_TEXT;
        }
        if ('peerExport' === $op) {
            $operation['description'] = 'Reads records with verified local ownership, in source ID order. '
                . 'The standard token, user permissions, and site boundary apply to rows and totals. '
                . 'Use the confirmed Remote FOG pairing to verify the source and stop if serverId changes. '
                . 'The cursor pages a live collection.'
                . (self::PEER_EXPORT_TEXT[$class] ?? '');
            self::_peerExportSchemas($class, $name, $schemas);
            if ('host' === $class) {
                $parameters[] = [
                    'name' => 'imageAssignments', 'in' => 'query',
                    'schema' => ['$ref' => '#/components/schemas/PeerImageAssignmentVersion'],
                    'description' => 'Request image references on each page after the host export advertises imageAssignments. '
                        . 'The same token must be allowed to pull the image. An unavailable reference is omitted.',
                ];
                $parameters[] = [
                    'name' => 'snapinAssignments', 'in' => 'query',
                    'schema' => ['$ref' => '#/components/schemas/PeerSnapinAssignmentVersion'],
                    'description' => 'Request ordered Snapin references after the host export advertises snapinAssignments. '
                        . 'The same token must be allowed to pull every assigned Snapin: one that it may not pull omits the '
                        . 'list of that host. The page then also holds the hosts that this server bound to another server.',
                ];
                $parameters[] = [
                    'name' => 'printerAssignments', 'in' => 'query',
                    'schema' => ['$ref' => '#/components/schemas/PeerPrinterAssignmentVersion'],
                    'description' => 'Request direct, locally assigned printer references after the host export advertises printerAssignments. '
                        . 'The page then also holds the hosts that this server bound to another server. '
                        . 'Requires HTTPS and the explicit printercatalog.export Bearer scope. The user of the token also needs '
                        . 'printer.view. Without the scope or that permission the answer is still 200 and leaves the lists out.',
                ];
                $parameters[] = [
                    'name' => 'hostSettings', 'in' => 'query',
                    'schema' => ['$ref' => '#/components/schemas/PeerHostSettingsVersion'],
                    'description' => 'Request the deployment settings of each host on each page after the host export '
                        . 'advertises hostSettings. A host that another server owns has none.',
                ];
            }
            if ('inventory' === $class) {
                $operation['description'] .= ' With observations=1, reads hardware collected by this server'
                    . ' with the canonical host reference and the collecting server ID. Tags are excluded.';
                $parameters[] = [
                    'name' => 'observations', 'in' => 'query',
                    'schema' => ['$ref' => '#/components/schemas/PeerInventoryObservationVersion'],
                    'description' => 'Use the observation representation if the host export advertises inventoryObservations.',
                ];
            }
        }
        if ($route['secret']) {
            $operation['description'] = ($operation['description'] ?? self::ISSUES[$class]) . self::SECRET_TEXT;
        }
        if ($parameters) {
            $operation['parameters'] = $parameters;
        }
        $bodies = [
            'create' => $name . 'Create',
            'replace' => $name . 'Replace',
            'patch' => $name . 'Patch',
            'startTask' => $name . 'TaskStart',
            'removeAgentSeat' => 'AgentSeatRemoval',
            'approve' => 'AgentEnrollmentApproval',
            'allowAgain' => 'AgentEnrollmentReopening',
            'setFirmwareMinimum' => 'FirmwareMinimumChange',
            'saveBiosProfile' => 'BiosProfileChange',
            'saveBiosProfileRevision' => 'BiosProfileChange',
            'renameBiosProfile' => 'BiosProfileRename',
            'importWim' => 'ImageWimImport',
            'createWimEdition' => 'ImageWimEditionCreate',
            'changeEngine' => 'ImageEngineChange',
            'moveToPool' => 'ImagePoolMove',
        ];
        if (isset($bodies[$op])) {
            $operation['requestBody'] = [
                // Only a request with no host needs one.
                'required' => 'approve' !== $op,
                'content' => self::_json(['$ref' => '#/components/schemas/' . $bodies[$op]]),
            ];
        }
        if ('setFirmwareMinimum' === $op) {
            $operation['description'] = 'Requires hardwaremodel.edit and firmware.approve. A null version removes the minimum for that GUID.';
        }
        if ('uploadSnapinFiles' === $op) {
            $operation['description'] = 'Name the multipart field `snapinFiles[]` to send several files, one part '
                . 'for each. `snapinFiles` without the brackets is one file. When that name is there more than '
                . 'once, the server gets only the last file and cannot tell that there were others.';
            $operation['requestBody'] = [
                'required' => true,
                'content' => [
                    // PHP reads a repeated field as a list only with the [].
                    'multipart/form-data' => [
                        'schema' => ['$ref' => '#/components/schemas/SnapinFilesUpload'],
                    ],
                ],
            ];
        }
        if (!isset($operation['description'])) {
            $operation['description'] = self::_describe($op, $class);
        }
        $operation['responses'] = self::_responses($route, $name);

        return $operation;
    }
    /**
     * The description of an operation that needs no text of its own.
     *
     * @param string $op    The operation.
     * @param string $class The lowercased class.
     *
     * @return string
     */
    private static function _describe($op, $class)
    {
        $tag = V2Routes::hasTag($class);
        $texts = [
            'openapi' => 'The server makes the document for each request, so it has the resources of the installed plugins too.',
            'serverInformation' => 'A fact that the server does not know is null.',
            'getFirmwareMinimums' => 'Each entry has the GUID of a device, the lowest version that is accepted, and the format of that version.',
            'getBiosProfiles' => 'Lists named BIOS profiles for this model.',
            'listBiosProfileObservations' => 'Lists BIOS capability observations the caller may see, newest first.',
            'getBiosProfileRevision' => 'Returns an immutable revision of this hardware model.',
            'saveBiosProfile' => 'Requires biosprofile.edit and access to the selected host observation.',
            'saveBiosProfileRevision' => 'Requires biosprofile.edit and access to the selected host observation. An outdated revision is refused.',
            'renameBiosProfile' => 'Changes the name without changing any saved revision.',
            'deleteBiosProfile' => 'Archives the profile and clears its model default if selected.',
            'getBiosProfileResult' => 'Returns the result recorded for this registered BIOS profile task.',
            'getScreen' => 'Answers the last text screen that FOS sent for the task. A read of an active task counts as a person who looks, so FOS sends faster. The last screen of a task that ended is deleted 7 days after FOS sent it. A task with no screen answers 404, as a missing task does.',
            'getPools' => 'Answers each storage node of the image that the caller can see, with the storage pool that has the files now and the other storage pools of that node. `job` is the move that runs now. The server asks no storage node.',
            'list' => 'Answers one page of the objects that the caller can see, and `page.nextCursor` gives the next page.',
            'get' => 'Answers the object with its `etag`, or a 304 with no body when `If-None-Match` holds the current one.',
            'create' => $tag
                ? 'Answers the new object, with its path in the `Location` header.'
                : 'Answers the new object.',
            'replace' => 'A body that leaves a writable field out is refused with a 422. Use PATCH to change some fields.',
            'patch' => 'A field that the body leaves out keeps its value, and a list in the body replaces the whole list.',
            'delete' => $tag
                ? 'Send `If-Match` to delete the object only when it is still the version that you read.'
                : 'The answer has no body.',
        ];
        if (isset(V2Routes::SERVICES[$class]['deletesLater'])) {
            $texts['delete'] = 'The server removes the files later, and the object has the state `deleting` until then.';
        }

        if ('replace' === $op || 'patch' === $op) {
            foreach (V2Entity::relations($class) as $field => $relation) {
                if (V2Entity::READ_ONLY !== ($relation['mode'] ?? '') && V2Entity::isMemberList($relation)) {
                    $texts[$op] .= sprintf(' `%s` can have any length, but one request can add at most %d ids to it.', $field, Route::EXPAND_MAX_ITEMS);
                }
            }
        }

        return $texts[$op];
    }
    /**
     * The id of an operation, as `<Noun>_<Action>`: Host_List, Host_StartTask,
     * Host_CancelTask. A generator splits it at the underscore.
     *
     * @param array  $route The entry of V2Routes::all().
     * @param string $name  The noun of its class.
     *
     * @return string
     */
    private static function _operationId(array $route, $name)
    {
        switch ($route['op']) {
            case 'openapi':
                return 'Meta_GetOpenApi';
            case 'serverInformation':
                return 'Server_GetInformation';
            case 'startTask':
                return $name . '_StartTask';
            case 'uploadSnapinFiles':
                return $name . '_UploadSnapinFiles';
            case 'liveList':
                return V2LiveList::LISTS[$route['route']]['operationId'];
        }
        // An action is named by the last segment of its path.
        $action = false === strpos($route['path'], '/actions/')
            ? $route['op']
            : substr((string)strrchr($route['path'], '/'), 1);

        return $name . '_' . V2Name::pascal($action);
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
            'liveList' => 'List ' . $path . '.',
            'peerExport' => 'Export a page of source-owned records.',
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
            'readWim' => 'List the editions of the WIM file in the folder of an image.',
            'importWim' => 'Import one index of the WIM file in the folder of an image.',
            'createWimEdition' => 'Make another image from the WIM file of an image.',
            'previewEngine' => 'Check if the imaging engine of an image can change.',
            'changeEngine' => 'Change the imaging engine of an image.',
            'retryEngineChange' => 'Try the stopped imaging engine change of an image again.',
            'cancelEngineChange' => 'Cancel the imaging engine change of an image.',
            'getPools' => 'Get where the files of an image are, and where they can go.',
            'getScreen' => 'Get the last screen of a task.',
            'moveToPool' => 'Move the files of an image to another storage pool.',
            'retryPoolMove' => 'Start the stopped move of an image again.',
            'cancelPoolMove' => 'Cancel the move of an image.',
            'install' => 'Install a plugin.',
            'rotateSecret' => 'Make a new signing secret for a webhook.',
            'approve' => 'Approve the sign-up of an agent.',
            'deny' => 'Deny the sign-up of an agent.',
            'allowAgain' => 'Return a denied agent enrollment to Pending for manual approval.',
            'removeAgentSeat' => 'Remove the agent of one operating system from a host.',
            'getFirmwareMinimums' => 'List the firmware minimum versions for a hardware model.',
            'setFirmwareMinimum' => 'Set or remove the minimum version for one device GUID.',
            'getBiosProfiles' => 'List named profile heads and scoped BIOS capability observations.',
            'getBiosProfileRevision' => 'Read a specific immutable revision of this hardware model.',
            'saveBiosProfile' => 'Create a revision using an authorized BIOS capability observation.',
            'saveBiosProfileRevision' => 'Save a new revision of a BIOS profile.',
            'renameBiosProfile' => 'Rename a BIOS profile.',
            'deleteBiosProfile' => 'Archive a BIOS profile.',
            'listBiosProfileObservations' => 'List scoped BIOS capability observations.',
            'getBiosProfileResult' => 'Read the recorded observation outcome for a registered BIOS profile task.',
            'uploadSnapinFiles' => 'Put snapin files on the master node of the storage group.',
            'serverInformation' => 'Get the version and the facts of the server that answers.',
        ];

        return $texts[$op];
    }
    /**
     * What a 400 of an operation can mean. A value of a field that is not
     * valid is a 422, but a rule of a model can refuse the write with a 400.
     *
     * @param array $route The entry of V2Routes::all().
     *
     * @return string
     */
    private static function _badRequest(array $route)
    {
        $op = $route['op'];
        $texts = [];
        if (!in_array($op, V2Handler::WITH_BODY, true)) {
            $texts[] = 'The request has a body that is not a JSON object. The operation takes no body.';
        } elseif ('uploadSnapinFiles' !== $op) {
            // The body of an upload is a form.
            $texts[] = 'The body is not a JSON object.';
        }
        if ('POST' === $route['method']) {
            $texts[] = 'The Idempotency-Key is not valid.';
        }
        // V2Service turns a rule of these two classes into a 422.
        $ruled = in_array($op, ['create', 'replace', 'patch'], true)
            && !$route['secret']
            && !in_array($route['class'], ['webhookendpoint', 'imagearchive'], true);
        if ($ruled || 'startTask' === $op || ('delete' === $op && 'setting' === $route['class'])) {
            $texts[] = 'A rule of the server refuses the request, and `detail` says why.';
        }

        return implode(' Or: ', $texts);
    }
    /**
     * The responses of an operation.
     *
     * @param array  $route The entry of V2Routes::all().
     * @param string $name  The noun of its class.
     *
     * @return array
     */
    private static function _responses(array $route, $name)
    {
        $op = $route['op'];
        $class = $route['class'];
        $read = V2Routes::hasTag($class);
        // Idempotency works on every POST.
        $keyed = 'POST' === $route['method'];
        $ref = static function ($schema) {
            return self::_json(['$ref' => '#/components/schemas/' . $schema]);
        };
        $etag = ['ETag' => ['$ref' => '#/components/headers/ETag']];
        $location = ['Location' => ['$ref' => '#/components/headers/Location']];
        $errors = ['401', '403', '422', '429', '500', '503'];
        switch ($op) {
            case 'openapi':
                $out = ['200' => ['description' => 'The document.', 'content' => $ref('OpenApiDocument')]];
                break;
            case 'list':
                $out = ['200' => ['description' => 'One page.', 'content' => $ref($name . 'List')]];
                break;
            case 'liveList':
                $out = ['200' => ['description' => 'One page.', 'content' => $ref($name . 'List')]];
                if ('' !== $class) {
                    $errors[] = '404';
                }
                break;
            case 'peerExport':
                $page = 'inventory' === $class ? 'PeerExportInventoryResponse' : 'PeerExport' . $name . 'Page';
                $out = ['200' => ['description' => 'One export page.', 'content' => $ref($page)]];
                break;
            case 'get':
                $out = [
                    '200' => ['description' => 'The object.', 'headers' => $etag, 'content' => $ref($name)],
                    '304' => ['description' => 'The object did not change.', 'headers' => $etag],
                ];
                $errors[] = '404';
                break;
            case 'create':
                $out = [
                    '201' => ['description' => 'The new object.']
                        + ($read ? ['headers' => $location] : [])
                        + ['content' => $ref($name . ($route['secret'] ? 'Issued' : ''))]
                ];
                array_push($errors, '400', '409');
                break;
            case 'rotateSecret':
                $out = ['200' => ['description' => 'The webhook and its new secret.', 'content' => $ref($name . 'Issued')]];
                array_push($errors, '400', '404', '409');
                break;
            case 'approve':
            case 'deny':
            case 'allowAgain':
                $out = ['200' => ['description' => 'The decision.', 'content' => $ref('AgentEnrollmentDecision')]];
                array_push($errors, '400', '404', '409');
                break;
            case 'removeAgentSeat':
                $out = ['204' => ['description' => 'The agent is removed.']];
                array_push($errors, '400', '404', '409');
                break;
            case 'getFirmwareMinimums':
                $out = ['200' => ['description' => 'The configured minimum versions.', 'content' => $ref('FirmwareMinimumList')]];
                $errors[] = '404';
                break;
            case 'setFirmwareMinimum':
                $out = ['204' => ['description' => 'The device minimum has been updated.']];
                array_push($errors, '400', '404', '409');
                break;
            case 'getBiosProfiles':
                $out = ['200' => ['description' => 'Profile heads.', 'content' => $ref('BiosProfileCatalog')]];
                $errors[] = '404';
                break;
            case 'listBiosProfileObservations':
                $out = ['200' => ['description' => 'A page of scoped observations.', 'content' => $ref('BiosProfileObservationPage')]];
                array_push($errors, '404', '422');
                break;
            case 'getBiosProfileRevision':
                $out = ['200' => ['description' => 'The immutable model revision.', 'content' => $ref('BiosProfileRevision')]];
                $errors[] = '404';
                break;
            case 'getBiosProfileResult':
                $out = ['200' => ['description' => 'The recorded result for the task.', 'content' => $ref('BiosProfileTaskResult')]];
                $errors[] = '404';
                break;
            case 'saveBiosProfile':
            case 'saveBiosProfileRevision':
                $out = ['201' => [
                    'description' => 'The profile and new revision identifiers.',
                    'headers' => $location,
                    'content' => $ref('BiosProfileSaved'),
                ]];
                array_push($errors, '400', '404', '409');
                break;
            case 'renameBiosProfile':
            case 'deleteBiosProfile':
                $out = ['204' => ['description' => 'The change was saved.']];
                array_push($errors, '400', '404', '409');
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
                array_push($errors, '400', '404', ...($read ? ['409', '412'] : []));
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
                $out = ['202' => ['description' => 'The delivery. The server sends it later.', 'content' => $ref(V2Routes::noun('webhookdelivery'))]];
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
            case 'readWim':
                $out = ['200' => ['description' => 'The file and its editions.', 'content' => $ref('ImageWimFile')]];
                array_push($errors, '400', '404', '409');
                break;
            case 'importWim':
                $out = ['202' => ['description' => 'The index is imported. A storage node verifies the file later.', 'content' => $ref('ImageWimImported')]];
                array_push($errors, '400', '404', '409');
                break;
            case 'createWimEdition':
                $out = ['201' => ['description' => 'The new image.', 'content' => $ref('ImageWimEditionCreated')]];
                array_push($errors, '400', '404', '409');
                break;
            case 'previewEngine':
                $out = ['200' => ['description' => 'The answer of the check. A refused check is a 200 too.', 'content' => $ref('ImageEnginePreview')]];
                array_push($errors, '400', '404', '409');
                break;
            case 'changeEngine':
            case 'retryEngineChange':
                $out = ['202' => ['description' => 'FOG deletes the data later, and then changes the engine. The action preview-engine shows the progress.', 'content' => $ref('ImageEngineJobAnswer')]];
                if ('changeEngine' === $op) {
                    $out = ['200' => ['description' => 'The engine is changed.', 'content' => $ref('ImageEngineChanged')]] + $out;
                }
                array_push($errors, '400', '404', '409');
                break;
            case 'cancelEngineChange':
                $out = ['200' => ['description' => 'The change is canceled.', 'content' => $ref('ImageEngineCanceled')]];
                array_push($errors, '400', '404', '409');
                break;
            case 'getScreen':
                $out = ['200' => ['description' => 'The screen.', 'content' => $ref('TaskScreen')]];
                $errors[] = '404';
                break;
            case 'getPools':
                $out = ['200' => ['description' => 'The storage nodes of the image, and the move.', 'content' => $ref('ImagePools')]];
                array_push($errors, '404', '409');
                break;
            case 'moveToPool':
            case 'retryPoolMove':
                $out = ['202' => ['description' => 'FOG moves the files later. `/images/{id}/pools` shows the progress.', 'content' => $ref('ImagePoolJobAnswer')]];
                array_push($errors, '400', '404', '409');
                break;
            case 'cancelPoolMove':
                $out = ['200' => ['description' => 'The move is canceled.', 'content' => $ref('ImagePoolCanceled')]];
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
        // A GET does not read its body.
        if ('GET' !== $route['method']) {
            $errors[] = '413';
        }
        $texts = [
            '400' => self::_badRequest($route),
            '401' => 'No Bearer token, or a bad one.',
            '403' => 'The role, the token scope or the network does not allow it, or the request is plain HTTP.',
            '404' => 'No such object, or it is outside the caller\'s sites.',
            '409' => 'It conflicts with the stored state.',
            '412' => 'The object changed since the tag was read, or the If-Match is not a strong tag (W/"..." never matches).',
            '413' => sprintf(
                'uploadSnapinFiles' === $op
                    ? 'The form is larger than post_max_size in php.ini, or a body that is not a form has more than %d bytes.'
                    : 'The body has more than %d bytes.',
                RouteRequest::MAX_V2_BODY
            ),
            '422' => 'A field or a query parameter is not valid. `errors` names each one.',
            '429' => 'Too many requests.',
            '500' => 'An internal error. The body holds the request id, not the cause.',
            '503' => 'The API is off, or the server is busy.',
        ];
        if ('liveList' === $op) {
            $texts['503'] .= '' === $class
                ? ' Or GitHub did not give the FOS releases (`upstream.unavailable`). The list is never empty for that.'
                : ' Or the storage node does not answer (`storagenode.unavailable`). The list is never empty for that.';
        }
        if (('delete' === $op && !$read) || in_array($op, ['renameBiosProfile', 'deleteBiosProfile'], true)) {
            $texts['422'] = 'A field or a query parameter is not valid, and `errors` names each one. Or the '
                . 'request has an If-Match (`request.if_match_refused`): no operation gives the tag of this object.';
        }
        foreach ($errors as $status) {
            $out[$status] = [
                'description' => $texts[$status],
                'content' => ['application/problem+json' => ['schema' => ['$ref' => '#/components/schemas/Problem']]],
            ];
        }
        if ('startTask' === $op) {
            $out['409']['description'] .= ' With `reportTaskConflicts: true`, a task conflict returns '
                . '`task.active_conflict` without creating tasks. When visible, `conflicts` contains entries with '
                . '`host`, `existingTask` and `actions`. `requestedTask` names the requested type. '
                . '`otherConflicts: true` says that tasks which the caller cannot see are in the way too. '
                . '`targetHostIds` is present when the caller can see the full authorized selection. '
                . 'Confirm cancellation before sending any `actions.cancelConfirmation` on the exact-task cancel call.';
        }
        ksort($out);
        foreach (array_keys($out) as $status) {
            $headers = ['FOG-Request-Id' => 'RequestId', 'FOG-API-Stability' => 'Stability'];
            // The caller is counted right after the sign-in, before the
            // operation runs, so every later answer has them. A 401 is always
            // before the count. Some 403 and 503 answers are, and some not.
            if (401 !== $status) {
                $headers += ['RateLimit-Policy' => 'RateLimitPolicy', 'RateLimit' => 'RateLimit'];
            }
            if (401 === $status) {
                $headers['WWW-Authenticate'] = 'WWWAuthenticate';
            }
            // A 503 has it when a lock was busy. Only these take a lock. A
            // POST answers 409 with it while its Idempotency-Key is in use.
            if (429 === $status
                || (409 === $status && $keyed)
                || (503 === $status && in_array($op, ['replace', 'patch', 'delete', 'startTask', 'rotateSecret'], true))
            ) {
                $headers['Retry-After'] = 'RetryAfter';
            }
            // Idempotency stores the answers that come after the sign-in and
            // the rate limit, and sends them again. A 403, a 404 and a 5xx are
            // stored only when the request changed something first (#4158).
            // Version 2 is frozen, so its 5xx gets no new header here. The
            // text of the IdempotencyKey parameter names it. A 413 comes
            // before the key is read.
            if ($keyed && $status < 500 && !in_array($status, [401, 413, 429], true)) {
                $headers['Idempotent-Replayed'] = 'IdempotentReplayed';
            }
            if ($route['secret'] && $status < 300) {
                $headers['Cache-Control'] = 'CacheControl';
            }
            foreach ($headers as $header => $component) {
                $out[$status]['headers'][$header] = ['$ref' => '#/components/headers/' . $component];
            }
        }

        return $out;
    }
    /**
     * The parameters whose values are the fields of a class.
     *
     * @param string $class   The lowercased class.
     * @param string $op      `list` or `get`.
     * @param array  $schemas The components, which gain the enums.
     *
     * @return array
     */
    private static function _fieldParameters($class, $op, array &$schemas)
    {
        $noun = V2Routes::noun($class);
        $readable = V2Entity::readable($class);
        $out = [
            self::_fieldsParameter(
                $schemas,
                $noun,
                array_merge($readable, array_keys(V2Entity::relations($class))),
                'id'
            )
        ];
        if ('list' !== $op) {
            return $out;
        }
        $out[] = self::_sortParameter(
            $schemas,
            $noun,
            V2Entity::sortable($class),
            sprintf(
                'The default is id. '
                    . 'A long text sorts by its first %d characters, and a text that is null as an empty one.',
                FOGManagerController::SORT_TEXT_LENGTH
            )
        );
        $out[] = self::_filterParameter(self::_filterProperties(V2Entity::fields($class), V2Entity::filterable($class)));

        return $out;
    }
    /**
     * The fields, sort and filter parameters of a live list.
     *
     * @param string $route   The key of V2LiveList::LISTS.
     * @param array  $schemas The components, which gain the enums.
     *
     * @return array
     */
    private static function _liveParameters($route, array &$schemas)
    {
        $list = V2LiveList::LISTS[$route];
        $fields = V2LiveList::fields($route);
        $names = array_keys($fields);

        return [
            self::_fieldsParameter($schemas, $list['schema'], $names, $list['key']),
            self::_sortParameter(
                $schemas,
                $list['schema'],
                $names,
                sprintf('The default is %s. A text sorts without case.', $list['key'])
            ),
            self::_filterParameter(self::_filterProperties($fields, $names)),
        ];
    }
    /**
     * The `fields` parameter.
     *
     * @param array  $schemas The components, which gain the enum.
     * @param string $noun    The noun of the schemas.
     * @param array  $names   The names it takes.
     * @param string $key     The field that is always in the answer.
     *
     * @return array
     */
    private static function _fieldsParameter(array &$schemas, $noun, array $names, $key)
    {
        return self::_listParameter(
            'fields',
            sprintf('The fields to answer, separated by commas. The %s is always there.', $key),
            self::_enum($schemas, $noun . 'Field', $names, true),
            ['maxItems' => Route::FIELDS_MAX_KEYS]
        );
    }
    /**
     * The `sort` parameter.
     *
     * @param array  $schemas  The components, which gain the enum.
     * @param string $noun     The noun of the schemas.
     * @param array  $sortable The names it takes.
     * @param string $note     The default sort, and how a value sorts.
     *
     * @return array
     */
    private static function _sortParameter(array &$schemas, $noun, array $sortable, $note)
    {
        return self::_listParameter(
            'sort',
            sprintf(
                'The fields to sort by, separated by commas, at most %d. A leading - sorts down. %s',
                Route::SORT_MAX_KEYS,
                $note
            ),
            self::_enum(
                $schemas,
                $noun . 'SortField',
                array_merge(
                    $sortable,
                    array_map(
                        static function ($name) {
                            return '-' . $name;
                        },
                        $sortable
                    )
                ),
                true
            ),
            ['maxItems' => Route::SORT_MAX_KEYS]
        );
    }
    /**
     * The `filter` parameter.
     *
     * @param array $properties What a filter on each field takes.
     *
     * @return array
     */
    private static function _filterParameter(array $properties)
    {
        return [
            'name' => 'filter',
            'in' => 'query',
            'style' => 'deepObject',
            'explode' => true,
            'description' => 'filter[field]=value is an equal test. '
                . 'filter[field][operator]=value uses one of: '
                . implode(', ', V2Routes::FILTER_KINDS['Text'])
                . '. The schema of the field names the ones it takes. '
                . 'In a like, * matches any text. All tests must match.',
            'schema' => [
                'type' => 'object',
                'properties' => $properties,
                'additionalProperties' => false,
            ],
        ];
    }
    /**
     * What a filter on each field takes: a value for the equal test, or the
     * operators with their values. V2Handler::filterTests() holds the rules.
     *
     * @param array $fields The field table.
     * @param array $valid  The names a filter may use.
     *
     * @return array
     */
    private static function _filterProperties(array $fields, array $valid)
    {
        $properties = [];
        foreach ($valid as $name) {
            $properties[$name] = ['$ref' => '#/components/schemas/' . V2Entity::filterKind($fields[$name]) . 'Filter'];
        }

        return $properties;
    }
    /**
     * The filter of one kind of value: the value of an equal test, or an
     * object of the operators. Two components for each kind.
     *
     * @return array
     */
    private static function _filterSchemas()
    {
        $values = [
            'Integer' => ['type' => 'integer'],
            'Boolean' => ['type' => 'boolean'],
            'Date' => ['type' => 'string', 'format' => 'date-time', 'example' => '2026-12-12T14:03:00Z'],
            'Day' => ['type' => 'string', 'format' => 'date', 'example' => '2026-12-12'],
        ];
        $texts = [
            'Name' => 'One of the values the field answers.',
            'Date' => 'A date and time is RFC 3339 with a zone (Z or an offset).',
            'Day' => 'A day is YYYY-MM-DD, with no time and no zone.',
        ];
        $schemas = [];
        foreach (V2Routes::FILTER_KINDS as $kind => $operators) {
            $value = $values[$kind] ?? ['type' => 'string'];
            $text = isset($texts[$kind]) ? ['description' => $texts[$kind]] : [];
            $schemas[$kind . 'Filter'] = [
                'oneOf' => [$value, ['$ref' => '#/components/schemas/' . $kind . 'FilterOperators']]
            ] + $text;
            $schemas[$kind . 'FilterOperators'] = self::_object(array_fill_keys($operators, $value), []) + $text;
        }

        return $schemas;
    }
    /**
     * A query parameter that takes a comma list of known names.
     *
     * @param string $name  The parameter.
     * @param string $text  Its description.
     * @param array  $names The $ref of the enum of the names.
     * @param array  $limit The `maxItems`, when the server has a limit.
     *
     * @return array
     */
    private static function _listParameter($name, $text, array $names, array $limit = [])
    {
        return [
            'name' => $name,
            'in' => 'query',
            'style' => 'form',
            'explode' => false,
            'description' => $text,
            'schema' => ['type' => 'array', 'items' => $names] + $limit,
        ];
    }
    /**
     * Makes a component and answers the $ref to it.
     *
     * Two that are the same share the name. A different one that wants a taken
     * name gets a number, so neither is lost. The schema of a class keeps its
     * name; only `fields` and `sort` take <Noun>Field and <Noun>SortField.
     *
     * @param array  $schemas The components.
     * @param string $name    The name it wants.
     * @param array  $schema  The component.
     * @param bool   $owner   Whether the name is one of a class, for itself.
     *
     * @return array
     */
    private static function _component(array &$schemas, $name, array $schema, $owner = false)
    {
        $free = $name;
        for ($i = 2; (!$owner && V2Routes::isSchemaName($free))
            || (isset($schemas[$free]) && $schemas[$free] !== $schema); $i++
        ) {
            $free = $name . $i;
        }
        if ($free !== $name) {
            error_log(sprintf('FOG API v2: the schema name %s is taken, so one schema is named %s.', $name, $free));
        }
        $schemas[$free] = $schema;

        return ['$ref' => '#/components/schemas/' . $free];
    }
    /**
     * A string enum as a component.
     *
     * @param array  $schemas The components.
     * @param string $name    The name it wants.
     * @param array  $values  The values.
     * @param bool   $owner   See _component().
     *
     * @return array
     */
    private static function _enum(array &$schemas, $name, array $values, $owner = false)
    {
        return self::_component($schemas, $name, ['type' => 'string', 'enum' => array_values($values)], $owner);
    }
    /**
     * Moves each enum and object of a field schema into a component. What else
     * the schema says stays where the field is.
     *
     * @param array  $schemas The components.
     * @param string $name    The noun and the field.
     * @param array  $schema  The schema of the field.
     *
     * @return array
     */
    private static function _named(array &$schemas, $name, array $schema)
    {
        if (isset($schema['enum'])) {
            $ref = self::_component($schemas, $name, array_intersect_key($schema, ['type' => 1, 'enum' => 1]));

            return $ref + array_diff_key($schema, ['type' => 1, 'enum' => 1]);
        }
        if (isset($schema['items'])) {
            // The item of `failureEntries` is a FailureEntry.
            $schema['items'] = self::_named($schemas, V2Name::noun($name), $schema['items']);

            return $schema;
        }
        if (isset($schema['properties'])) {
            foreach ($schema['properties'] as $property => $value) {
                $schema['properties'][$property] = self::_named($schemas, $name . ucfirst($property), $value);
            }

            return self::_component($schemas, $name, $schema);
        }

        return $schema;
    }
    /**
     * Adds the schemas of a live list: the object and its page.
     *
     * @param string $route   The key of V2LiveList::LISTS.
     * @param array  $schemas The components.
     *
     * @return void
     */
    private static function _liveSchemas($route, array &$schemas)
    {
        $list = V2LiveList::LISTS[$route];
        $name = $list['schema'];
        $properties = [];
        foreach ($list['fields'] as $field => $spec) {
            list($kind, $text, $example) = $spec;
            $said = ['description' => $text, 'example' => $example];
            $types = [
                'int' => ['type' => 'integer'],
                'text' => ['type' => 'string'],
                'date' => ['type' => 'string', 'format' => 'date-time'],
            ];
            // The enum names its values, so it needs no example, and fog-sdk
            // refuses one beside a $ref.
            $properties[$field] = 'enum' === $kind
                ? self::_openEnum($schemas, $name . ucfirst($field), $spec[3]) + ['description' => $text]
                : $types[$kind] + $said;
            if ('downloadUrl' === $field) {
                $properties[$field]['format'] = 'uri';
            }
            // The id is a number of GitHub, which can pass 32 bits.
            if ('id' === $field) {
                $properties[$field]['format'] = 'int64';
            }
        }
        $schemas[$name] = self::_object($properties, [$list['key']]) + ['description' => self::EVERY_PROPERTY];
        $schemas[$name . 'List'] = self::_pageOf($name);
    }
    /**
     * The page of a list of objects.
     *
     * @param string $name The schema of an object.
     *
     * @return array
     */
    private static function _pageOf($name)
    {
        return self::_object(
            [
                'data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/' . $name]],
                'page' => ['$ref' => '#/components/schemas/Page'],
                'links' => ['$ref' => '#/components/schemas/PageLinks'],
            ],
            ['data', 'page', 'links']
        );
    }
    /**
     * Adds the schemas of a class: the object, its page and its request
     * bodies.
     *
     * @param string $class   The lowercased class.
     * @param array  $schemas The components.
     *
     * @return void
     */
    private static function _classSchemas($class, array &$schemas)
    {
        $name = V2Routes::noun($class);
        $read = $create = $update = [];
        $hidden = RouteFieldPolicy::_hiddenValueFields($class);
        foreach (V2Entity::fields($class) as $field => $def) {
            $schema = $def['schema'] ?? self::_fieldSchema($class, $field, $def);
            unset($schema['readOnly'], $schema['writeOnly'], $schema['nullable']);
            if (isset(self::EXAMPLES[$class][$field])) {
                $schema['example'] = self::EXAMPLES[$class][$field];
            }
            $values = V2Entity::values($class, $field);
            if (null !== $values) {
                $enum = $name . ucfirst($field);
                if ('webhookevent' === $class) {
                    $schema = ['$ref' => '#/components/schemas/WebhookEventType'];
                } elseif (isset($schema['items'])) {
                    $schema['items'] = self::_openEnum($schemas, 'WebhookSubscription', $values, true);
                } else {
                    $schema = self::_openEnum($schemas, $enum, $values)
                        + array_diff_key($schema, ['type' => 1, 'enum' => 1]);
                }
            }
            if ('imageverification' === $class && 'failures' === $field) {
                $schema['properties']['items']['items']['properties']['problem'] = self::_openEnum(
                    $schemas,
                    $name . 'FailuresItemProblem',
                    ImageIntegrity::PROBLEMS
                );
            }
            // #3535: who may set it, as in the v1 document.
            if ('multicastsession' === $class && 'siteID' === $def['key']) {
                $schema['description'] = 'The site of the session, null for all sites. Only a host of '
                    . 'that site, or of no site, may join. A user who is limited to sites '
                    . 'may name one of their own. Without it, a create takes their '
                    . 'only site, and is refused (400) when they have several or '
                    . 'none. A limited user never makes a session of all sites.';
            }
            // Not the v1 text: an edit on v1 ignores a null, v2 takes it.
            if ('hardwaremodelrule' === $class && 'manufacturerID' === $def['key']) {
                $schema['description'] = 'The manufacturer whose machines the rule matches. null is any '
                    . 'manufacturer: the rule then applies to every machine. To ask for it, a create or an '
                    . 'edit sends null or 0. A create that leaves the field out or sends an empty string is '
                    . 'refused with a 422. A PATCH that leaves it out keeps the stored value.';
            }
            if ('hardwaremodelrule' === $class && 'order' === $def['key']) {
                $schema['description'] .= ' A write of null puts the rule at the end.';
            }
            if (in_array($def['key'], $hidden, true)) {
                $schema['x-fog-sensitive'] = 'masked';
                $schema['description'] = 'The answer is null when the value is a secret.';
            }
            $schema = self::_named($schemas, $name . ucfirst($field), $schema);
            $answer = $schema;
            // A zero date answers null, and so does a masked setting value.
            if ($def['nullable']
                || in_array($schema['format'] ?? '', ['date', 'date-time'], true)
                || in_array($def['key'], $hidden, true)
            ) {
                $answer['nullable'] = true;
            }
            if ($def['nullable']
                && (!$def['required']
                || in_array($def['key'], RouteFieldPolicy::EXPLICIT_NONE[$class] ?? [], true))
            ) {
                $schema['nullable'] = true;
            }
            if (V2Entity::WRITE_ONLY === $def['mode']) {
                $schema['writeOnly'] = true;
                // Only a secret is write-only, and no answer holds one.
                $schema['x-fog-sensitive'] = 'always';
                $schema['description'] = 'Never returned by the API.';
                if ('string' === ($schema['type'] ?? '')) {
                    $schema['format'] = self::SECRET_FORMAT;
                }
                $create[$field] = $update[$field] = $schema;
                continue;
            }
            $read[$field] = V2Entity::READ_ONLY === $def['mode'] ? ['readOnly' => true] + $answer : $answer;
            if (V2Entity::READ_ONLY === $def['mode']) {
                // Taken back with the value the object has.
                // The tag is the exception: it is a precondition there, and a
                // generator leaves a readOnly field out of a request.
                $update[$field] = V2Entity::TAG_FIELD === $field ? $answer : ['readOnly' => true] + $answer;
                continue;
            }
            if ('webhookendpoint' === $class && 'events' === $field) {
                $schema['maxItems'] = Endpoints::MAX_EVENTS;
            }
            $create[$field] = $schema;
            $update[$field] = in_array($def['key'], $hidden, true) ? $answer : $schema;
            if (V2Entity::CREATE_ONLY === $def['mode']) {
                // Not the v1 text: v1 ignores another value, v2 refuses it.
                $update[$field] = ['readOnly' => true, 'description' => self::CREATE_ONLY_TEXT] + $update[$field];
            }
        }
        foreach (V2Entity::relations($class) as $field => $relation) {
            $list = [
                'type' => 'array',
                'items' => 'macs' === $field
                    ? ['type' => 'string', 'pattern' => V2Entity::MAC_PATTERN, 'example' => self::MAC_EXAMPLE]
                    : ['type' => 'integer', 'minimum' => 1],
                'description' => 'macs' === $field
                    ? 'Every MAC address of the host. The first one is the primary.'
                    : 'The whole list. A write replaces it.',
            ];
            if (V2Entity::READ_ONLY === ($relation['mode'] ?? '')) {
                $list['description'] = 'Read-only. ' . V2Entity::READ_ONLY_LISTS[$class][$field];
                $read[$field] = ['readOnly' => true] + $list;
                $update[$field] = ['readOnly' => true] + $list;
                continue;
            }
            $read[$field] = $list;
            // Not in the answer: a stored list can be longer.
            $limit = ['maxItems' => 'macs' === $field ? Route::MACS_MAX_ITEMS : Route::EXPAND_MAX_ITEMS];
            $create[$field] = $list + $limit;
            // An edit counts only the ids that it adds, which no keyword says.
            $update[$field] = $list + (V2Entity::isMemberList($relation) ? [] : $limit);
        }
        $schemas[$name] = self::_object($read, ['id']) + ['description' => self::EVERY_PROPERTY];
        $schemas[$name . 'List'] = self::_pageOf($name);
        $ops = V2Routes::operations($class);
        if (in_array('replace', $ops, true)) {
            $schemas[$name . 'Replace'] = self::_object($update, V2Entity::neededByPut($class));
            $schemas[$name . 'Patch'] = self::_object($update, []);
        }
        if (isset(V2Service::SECRETS[$class])) {
            $schemas[$name . 'Issued'] = self::_issued($class, $read);
        }
        if ('webhookendpoint' === $class) {
            // A new webhook is not paused, and gets the bodies of this version.
            unset($create['paused']);
            $create['apiVersion']['default'] = EventBody::VERSION;
        }
        if ('agentenrolltoken' === $class) {
            $create['uses']['minimum'] = 1;
        }
        foreach (V2Entity::CREATE_FIELDS[$class] ?? [] as $field => $def) {
            $create[$field] = $def['schema'];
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
            $schemas[$name . 'TaskStart'] = self::_taskStart($class, $schemas);
        }
    }
    /**
     * The answer that shows a secret: the object and the secret. The schema
     * of the object never has it.
     *
     * @param string $class The lowercased class.
     * @param array  $read  The properties of the object.
     *
     * @return array
     */
    private static function _issued($class, array $read)
    {
        $secret = V2Service::SECRETS[$class];

        return self::_object(
            $read + [
                $secret => [
                    'type' => 'string',
                    'format' => self::SECRET_FORMAT,
                    'description' => self::SECRET_TEXTS[$class],
                ],
            ],
            ['id', $secret]
        ) + ['description' => 'This answer holds every property.'];
    }
    /**
     * The schemas of a boot PIN. No answer but the one of the create has a
     * PIN, so there is no schema of the object and no page.
     *
     * @return array
     */
    private static function _bootPinSchemas()
    {
        $texts = [
            'imageId' => 'The image the PIN deploys. Send this or `multicastSessionId`.',
            'multicastSessionId' => 'The multicast session the PIN joins. Send this or `imageId`.',
            'minutes' => sprintf(
                'How many minutes the PIN works, up to the FOG_BOOT_PIN_MAX_MINUTES setting (%d on a new '
                . 'server). A body without it uses the FOG_BOOT_PIN_MINUTES setting.',
                BootPin::DEFAULT_MAX_MINUTES
            ),
            'unattended' => 'With `imageId` only: true starts the deploy with no question at the computer.',
        ];
        $create = [];
        foreach (V2Service::PIN_FIELDS as $name => $type) {
            $create[$name] = ['type' => $type, 'description' => $texts[$name]]
                + ('integer' === $type ? ['minimum' => 1] : []);
        }
        $read = [];
        foreach (V2Entity::fields('bootpin') as $name => $def) {
            $read[$name] = ['readOnly' => true] + self::_fieldSchema('bootpin', $name, $def);
        }

        return [
            'BootPinCreate' => self::_object($create, [])
                + ['description' => 'Exactly one of `imageId` and `multicastSessionId` is there.'],
            'BootPinIssued' => self::_issued('bootpin', $read),
        ];
    }
    /**
     * The schema of a stored field: the one v1 has, unless v2 gives the value
     * a type or names of its own.
     *
     * @param string $class The lowercased class.
     * @param string $name  The v2 name.
     * @param array  $def   The entry of V2Entity::fields().
     *
     * @return array
     */
    private static function _fieldSchema($class, $name, array $def)
    {
        $schema = OpenAPI::versionedFieldSchema($class, $def['key'], $def['definition']);
        if ($def['flag'] || null !== $def['names']) {
            $own = ['type' => $def['flag'] ? 'boolean' : 'string'];
            if (isset($schema['default'])) {
                $own['default'] = V2Entity::shown($def, $schema['default']);
            }
            $schema = $own;
        }
        if (null !== $def['numbers']) {
            $schema['enum'] = $def['numbers'];
        }
        if (isset(self::TEXTS[$class][$name])) {
            $schema['description'] = self::TEXTS[$class][$name];
        }
        $type = strtolower((string)strtok($def['definition'], ' ('));
        // An enum becomes a component, which _integerFormats() gives its own.
        if ('integer' === ($schema['type'] ?? '') && !isset($schema['enum'])) {
            // An id, also of a row with no foreign key, and a column that
            // can pass 32 bits.
            $wide = 'id' === $name || 'Id' === substr($name, -2) || null !== $def['parent'] || 'bigint' === $type
                || ('int' === $type && false !== stripos($def['definition'], 'unsigned'));
            $schema += ['format' => $wide ? 'int64' : 'int32'];
        }

        return $schema + self::_textLimit($class, $name, $def, $schema);
    }
    /**
     * The `maxLength` of a text column that a request writes, as
     * RouteEntityWrite::_assertFieldLengths() refuses a longer value. That
     * method does not check the value of a setting, and nor does this.
     *
     * @param string $class  The lowercased class.
     * @param string $name   The v2 name.
     * @param array  $def    The entry of V2Entity::fields().
     * @param array  $schema The schema so far.
     *
     * @return array The keyword, or [].
     */
    private static function _textLimit($class, $name, array $def, array $schema)
    {
        $type = strtolower((string)strtok($def['definition'], ' ('));
        if ('string' !== ($schema['type'] ?? '') || !isset(RouteEntityWrite::TEXT_BYTES[$type]) || 'longtext' === $type
            || V2Entity::READ_ONLY === $def['mode'] || null !== V2Entity::values($class, $name)
            || in_array($def['key'], Route::SAVE_REWRITES[$class] ?? [], true)
            || !array_intersect(['create', 'replace', 'patch'], V2Routes::operations($class))
        ) {
            return [];
        }
        $vars = RouteRead::_classVars($class);
        $plain = StoredSecret::plainLimit($vars['databaseTable'], $vars['databaseFields'][$def['key']] ?? '');

        return ['maxLength' => $plain > 0 ? $plain : RouteEntityWrite::TEXT_BYTES[$type]];
    }
    /**
     * An enum of values the server writes, as a component a client must not
     * treat as the whole list.
     *
     * @param array  $schemas The components.
     * @param string $name    The name it wants.
     * @param array  $values  The values.
     * @param bool   $owner   See _component().
     *
     * @return array
     */
    private static function _openEnum(array &$schemas, $name, array $values, $owner = false)
    {
        return self::_component(
            $schemas,
            $name,
            [
                'type' => 'string',
                'description' => self::OPEN,
                'enum' => array_values(array_unique($values)),
            ],
            $owner
        );
    }
    /**
     * The webhooks of the document: the requests FOG sends to a webhook with
     * apiVersion v2. They are the ones of v1 (OpenAPI::webhookParts()) with
     * the body EventBody makes and the names v2 gives its components and
     * paths.
     *
     * @param array $schemas The components, which gain the event schemas.
     *
     * @return array Wire name => Path Item.
     */
    private static function _webhooks(array &$schemas)
    {
        $parts = OpenAPI::webhookParts();
        $type = self::_openEnum($schemas, 'WebhookEventType', array_keys($parts), true);
        $paths = [
            'PUT /webhook/{id}' => 'PATCH /webhooks/{id}',
            'POST /webhook/{id}/test' => 'POST /webhooks/{id}/actions/test',
            '`data.stateID`' => '`data.stateId`',
            '`data.endpoint` is the endpoint id' => '`data.webhookId` is the webhook id',
            '`data.endpoint`' => '`data.webhookId`',
        ];
        $texts = [
            'endpoint' => 'The id of the webhook the test is for.',
            'fields' => 'The names version 2 has for the properties that changed, sorted. Never their '
                . 'values. A property that version 2 does not have is left out, so the list can be '
                . 'empty. The properties that the server writes itself (for example a ping or a '
                . 'check-in time) are not listed, and a change to only those sends no event.',
        ];
        $webhooks = [];
        foreach ($parts as $wire => list($item, $body)) {
            $name = V2Routes::eventName($wire);
            $data = $body['properties']['data'];
            $properties = [];
            foreach ($data['properties'] as $key => $property) {
                if (isset($texts[$key])) {
                    $property['description'] = $texts[$key];
                }
                $properties[EventBody::name($key)] = $property;
            }
            $data['properties'] = $properties;
            $data['required'] = array_map([EventBody::class, 'name'], $data['required']);
            // A later release can add a member to the event or to its data.
            unset($data['unevaluatedProperties'], $body['unevaluatedProperties']);
            $schemas[$name . 'Data'] = $data;
            $body['description'] .= self::V1_BODY;
            $body['required'] = ['id', 'type', 'apiVersion', 'occurredAt', 'data'];
            $body['properties'] = [
                'id' => $body['properties']['id'],
                'type' => ['type' => 'string', 'const' => $wire],
                'apiVersion' => [
                    'type' => 'string',
                    'const' => EventBody::VERSION,
                    'description' => 'The version of this body.',
                ],
                'occurredAt' => $body['properties']['occurredAt'],
                'data' => ['$ref' => '#/components/schemas/' . $name . 'Data'],
            ];
            $schemas[$name] = $body;
            $envelope = $body;
            $post = $item['post'];
            $post['tags'] = ['webhooks'];
            $post['description'] = strtr($post['description'], $paths) . self::V1_BODY;
            $post['responses']['default']['description'] = strtr($post['responses']['default']['description'], $paths);
            foreach ($post['parameters'] as $i => $parameter) {
                if (isset($parameter['schema']['enum'])) {
                    $post['parameters'][$i]['schema'] = ['type' => 'string', 'const' => $wire];
                }
                // A generator reads the example beside the pattern.
                if (isset($parameter['schema']['pattern'])) {
                    $post['parameters'][$i]['schema']['example'] = $parameter['example'];
                }
            }
            $post['requestBody']['content'] = self::_json(['$ref' => '#/components/schemas/' . $name]);
            $webhooks[$wire] = ['post' => $post];
        }
        $envelope['description'] = 'The body of any delivery. `type` names the event, and `data` '
            . 'is the schema of that event (Event<Name>Data). A consumer must ignore a member it '
            . 'does not know.' . self::V1_BODY;
        $envelope['properties']['type'] = $type;
        $envelope['properties']['data'] = ['type' => 'object'];
        $schemas['Event'] = $envelope;

        return $webhooks;
    }
    /**
     * The body of a task start.
     *
     * @param string $class   `host` or `group`.
     * @param array  $schemas The components, which gain the enum.
     *
     * @return array
     */
    private static function _taskStart($class, array &$schemas)
    {
        $texts = [
            'taskTypeID' => 'The id of the task type, from /task-types.',
            'biosProfileRevisionID' => 'BIOS Profile Read and Compare only: omit for the model default, or use zero for discovery alone.',
            'deploySnapins' => 'true for every snapin of the host, or the id of one. An All Snapins task '
                . 'without it runs every snapin. A Single Snapin task must name one snapin. For both, a value '
                . 'that is not usable answers 400.',
            'cancelSnapins' => 'Capture only: cancel the queued snapins of the host first.',
            'firmwareFirst' => 'Deploy only: install the approved firmware before the image. '
                . 'With the setting FOG_FIRMWARE_WITH_DEPLOY on before, a Deploy of an image that is not WIM '
                . 'does this without asking, but it does not wait for the firmware window or limit. true waits. '
                . 'The setting does the same for a Deploy - No Snapins task and for a Multicast task, '
                . 'where the host updates before it joins its session.',
            'passreset' => 'Password reset only: the local account name.',
            'sessionjoin' => 'group' === $class
                ? 'Multicast only. A group never joins a session: it always starts one. The task is refused when '
                . '`taskName` names an unfinished archived session of an image the group deploys.'
                : 'Multicast only: join the unfinished session that `taskName` names. An archived session must send the '
                . 'image of the host, and so must a Current one. When no session matches, a new one starts. '
                . 'The task is refused when no Current session matches and the name is on an archived session '
                . 'of another image.',
            'generation' => ('group' === $class ? 'Multicast only. ' : 'Deploy only, unicast or multicast. ')
                . 'Select an archived generation of the image the task deploys. '
                . ('group' === $class ? '`imageId` must name that image. ' : '')
                . 'A multicast needs a capture manifest '
                . 'for it, and always starts a new session. Omit for Current.',
            'imageID' => 'The image every host receives.',
            'conflicts' => 'For a host that has a queued task: exclude the host, or replace the task. '
                . 'With `reportTaskConflicts: true` the request answers 400.',
            'splitByStorageGroup' => 'Multicast only: start one session for each storage group.',
            'reportTaskConflicts' => 'Opt in to a task.active_conflict problem with authorized task details. '
                . 'A conflict stops creation for the entire target set.'
                . ('group' === $class ? ' It cannot go with `conflicts`: the request then answers 400.' : ''),
            'targetHostIds' => 'With reportTaskConflicts enabled, use exactly these reachable group members.',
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
                $schema = self::_enum($schemas, V2Routes::noun($class) . 'Conflicts', V2Handler::CONFLICTS);
            }
            if ('generation' === $key || 'biosProfileRevisionID' === $key) {
                $schema['minimum'] = 0;
                $schema['maximum'] = 2147483647;
            }
            if ('biosProfileRevisionID' === $key) {
                $schema['format'] = 'int64';
            }
            if ('targetHostIds' === $key) {
                $schema['items'] = ['type' => 'integer', 'minimum' => 1];
                $schema['minItems'] = 1;
            }
            if (isset($texts[$key])) {
                $schema['description'] = $texts[$key];
            }
            $properties[V2Name::field($key)] = $schema;
        }

        return self::_object($properties, ['taskTypeId']);
    }
    /**
     * Opens the schemas of answers. A new field of an answer is no break
     * (ADR 0050), but a client that checks an answer against a closed schema
     * would refuse it. A request stays closed: an unknown field is a 422. A
     * closed schema that both use gets a copy for the request, <Name>Input.
     *
     * @param array $schemas The components.
     * @param array $paths   The paths, which get the names of the copies.
     * @param array $answers The webhooks: what they send is read like an answer.
     *
     * @return array The components.
     */
    private static function _openAnswers(array $schemas, array &$paths, array $answers)
    {
        $prefix = '#/components/schemas/';
        $find = static function ($node, array &$found) use (&$find, $schemas, $prefix) {
            foreach ((array)$node as $key => $value) {
                if (is_array($value)) {
                    $find($value, $found);
                } elseif ('$ref' === $key) {
                    $name = substr((string)$value, strlen($prefix));
                    if (isset($schemas[$name]) && !isset($found[$name])) {
                        $found[$name] = true;
                        $find($schemas[$name], $found);
                    }
                }
            }
        };
        $sent = $answered = [];
        $find($answers, $answered);
        foreach ($paths as $item) {
            // A filter is a request too, and is in the parameters.
            $find(array_column($item, 'parameters'), $sent);
            $find(array_column($item, 'requestBody'), $sent);
            $find(array_column($item, 'responses'), $answered);
        }
        $copies = [];
        foreach (array_keys(array_intersect_key($sent, $answered)) as $name) {
            if (false === ($schemas[$name]['additionalProperties'] ?? null)) {
                $copies[$prefix . $name] = self::_component($schemas, $name . 'Input', $schemas[$name])['$ref'];
                $sent[substr($copies[$prefix . $name], strlen($prefix))] = true;
                unset($sent[$name]);
            }
        }
        $rename = static function (array $node) use (&$rename, $copies) {
            foreach ($node as $key => $value) {
                if (is_array($value)) {
                    $node[$key] = $rename($value);
                } elseif ('$ref' === $key) {
                    $node[$key] = $copies[$value] ?? $value;
                }
            }

            return $node;
        };
        foreach ($paths as $path => $item) {
            foreach ($item as $method => $operation) {
                foreach (['parameters', 'requestBody'] as $part) {
                    if (isset($operation[$part])) {
                        $paths[$path][$method][$part] = $rename($operation[$part]);
                    }
                }
            }
        }
        $open = static function (array $schema) use (&$open) {
            if (false === ($schema['additionalProperties'] ?? null)) {
                unset($schema['additionalProperties']);
            }
            if (isset($schema['properties'])) {
                $schema['properties'] = array_map($open, $schema['properties']);
            }
            if (isset($schema['items'])) {
                $schema['items'] = $open($schema['items']);
            }

            return $schema;
        };

        return array_map($rename, array_intersect_key($schemas, $sent)) + array_map($open, array_diff_key($schemas, $sent));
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
        // The enum of the field `engine` of an image.
        $engine = ['$ref' => '#/components/schemas/ImageEngine'];

        return [
            'PeerExportVersion' => ['type' => 'integer', 'enum' => [V2PeerExport::VERSION]],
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
                        'items' => ['$ref' => '#/components/schemas/StartedTask'],
                    ],
                ],
                ['tasks']
            ),
            'TaskScreen' => self::_object(
                [
                    'rows' => ['type' => 'integer', 'minimum' => 1, 'maximum' => FosScreen::MAX_ROWS],
                    'cols' => ['type' => 'integer', 'minimum' => 1, 'maximum' => FosScreen::MAX_COLS],
                    'age' => ['type' => 'integer', 'minimum' => 0, 'description' => 'The seconds since FOS sent the screen.'],
                    'ended' => ['type' => 'boolean', 'description' => 'True when the task ended, so this is its last screen.'],
                    'lines' => [
                        'type' => 'array',
                        'description' => 'One list for each row. Each entry is a run of one color: the text, then the color as a VGA attribute from 0 to 127.',
                        'items' => [
                            'type' => 'array',
                            'items' => [
                                'type' => 'array',
                                'items' => ['oneOf' => [['type' => 'string'], ['type' => 'integer']]],
                                'minItems' => 2,
                                'maxItems' => 2,
                            ],
                        ],
                    ],
                ],
                ['rows', 'cols', 'age', 'ended', 'lines']
            ),
            'FirmwareMinimumChange' => self::_object([
                'guid' => ['type' => 'string', 'format' => 'uuid'],
                'version' => ['type' => 'string', 'nullable' => true, 'maxLength' => HostFirmware::MAX_VERSION],
                'versionFormat' => ['type' => 'string', 'description' => 'The fwupd VersionFormat. Required when setting a version.'],
            ], ['guid', 'version']),
            'BiosProfileProvider' => ['type' => 'string', 'enum' => ['thinklmi', 'hp-bioscfg', 'dell-wmi-sysman']],
            'BiosProfileMode' => ['type' => 'string', 'enum' => ['required', 'optional', 'unmanaged']],
            'BiosProfileStatus' => ['type' => 'string', 'enum' => ['observed', 'compared', 'unsupported', 'target-changed']],
            'BiosProfileSettingStatus' => ['type' => 'string', 'enum' => ['match', 'different', 'unknown', 'unsupported', 'unmanaged']],
            'BiosProfileChange' => self::_object([
                'observation' => ['type' => 'integer', 'minimum' => 1],
                'provider' => ['$ref' => '#/components/schemas/BiosProfileProvider'],
                'name' => ['type' => 'string', 'maxLength' => 128],
                'expectedRevision' => ['type' => 'integer', 'minimum' => 0],
                'default' => ['type' => 'boolean'],
                'desired' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/BiosProfileValue']],
            ], ['observation', 'provider', 'name', 'expectedRevision', 'default', 'desired']),
            'BiosProfileRename' => self::_object(['name' => ['type' => 'string', 'maxLength' => 128]], ['name']),
            'BiosProfileValue' => self::_object([
                'id' => ['type' => 'string'],
                'mode' => ['$ref' => '#/components/schemas/BiosProfileMode'],
                'textValue' => ['type' => 'string'],
                'integerValue' => ['type' => 'integer'],
            ], ['id', 'mode']),
            'BiosProfileDesiredValue' => self::_object([
                'id' => ['type' => 'string'],
                'mode' => ['$ref' => '#/components/schemas/BiosProfileMode'],
                'type' => ['$ref' => '#/components/schemas/BiosProfileCapabilityType'],
                'textValue' => ['type' => 'string'],
                'integerValue' => ['type' => 'integer'],
            ], ['id', 'mode', 'type']),
            'BiosProfileObservationProviderTarget' => self::_object([
                'vendor' => ['type' => 'string'],
                'model' => ['type' => 'string'],
                'variant' => ['type' => 'string'],
                'firmware' => ['type' => 'string'],
                'provider' => ['$ref' => '#/components/schemas/BiosProfileProvider'],
            ], ['vendor', 'model', 'variant', 'firmware', 'provider']),
            'BiosProfileRevisionProfileTarget' => self::_object([
                'vendor' => ['type' => 'string'],
                'model' => ['type' => 'string'],
                'variant' => ['type' => 'string'],
                'provider' => ['$ref' => '#/components/schemas/BiosProfileProvider'],
            ], ['vendor', 'model', 'variant', 'provider']),
            'BiosProfileRevisionProfile' => self::_object([
                'target' => ['$ref' => '#/components/schemas/BiosProfileRevisionProfileTarget'],
                'desired' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/BiosProfileDesiredValue']],
            ], ['target', 'desired']),
            'BiosProfileRevision' => self::_object([
                'revision' => ['type' => 'integer'],
                'profile' => ['$ref' => '#/components/schemas/BiosProfileRevisionProfile'],
            ], ['revision', 'profile']),
            'BiosProfileCatalog' => self::_object([
                'profiles' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/BiosProfileCatalogProfile']],
            ], ['profiles']),
            'BiosProfileCatalogProfile' => self::_object([
                'id' => ['type' => 'integer'],
                'name' => ['type' => 'string'],
                'default' => ['type' => 'boolean'],
                'revision' => ['type' => 'integer'],
                'profile' => ['$ref' => '#/components/schemas/BiosProfileRevisionProfile'],
            ], ['id', 'name', 'default', 'revision', 'profile']),
            'BiosProfileCatalogObservation' => self::_object([
                'id' => ['type' => 'integer'],
                'observedAt' => ['type' => 'string', 'format' => 'date-time'],
                'providers' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/BiosProfileObservationProvider']],
            ], ['id', 'observedAt', 'providers']),
            'BiosProfileObservationPage' => self::_object([
                'data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/BiosProfileCatalogObservation']],
                'page' => ['$ref' => '#/components/schemas/Page'],
                'links' => ['$ref' => '#/components/schemas/PageLinks'],
            ], ['data', 'page', 'links']),
            'BiosProfileObservationProvider' => self::_object([
                'target' => ['$ref' => '#/components/schemas/BiosProfileObservationProviderTarget'],
                'settings' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/BiosProfileCapability']],
            ], ['target', 'settings']),
            'BiosProfileCapabilityType' => [
                'type' => 'string', 'enum' => ['enumeration', 'integer', 'string', 'unsupported'],
            ],
            'BiosProfileCapabilityAccess' => [
                'type' => 'string', 'enum' => ['read-only', 'reported-writable', 'unknown'],
            ],
            'BiosProfileCapability' => self::_object([
                'provider' => ['$ref' => '#/components/schemas/BiosProfileProvider'],
                'id' => ['type' => 'string'],
                'label' => ['type' => 'string'],
                'type' => ['$ref' => '#/components/schemas/BiosProfileCapabilityType'],
                'access' => ['$ref' => '#/components/schemas/BiosProfileCapabilityAccess'],
                'choices' => ['type' => 'array', 'items' => ['type' => 'string']],
                'textValue' => ['type' => 'string'],
                'integerValue' => ['type' => 'integer'],
                'min' => ['type' => 'integer', 'nullable' => true],
                'max' => ['type' => 'integer', 'nullable' => true],
                'step' => ['type' => 'integer', 'nullable' => true],
                'minLength' => ['type' => 'integer', 'nullable' => true],
                'maxLength' => ['type' => 'integer', 'nullable' => true],
            ], ['provider', 'id', 'label', 'type', 'access', 'choices', 'min', 'max', 'step', 'minLength', 'maxLength']),
            'BiosProfileSaved' => self::_object([
                'id' => ['type' => 'integer'],
                'revision' => ['type' => 'integer'],
            ], ['id', 'revision']),
            'BiosProfileTaskResult' => self::_object([
                'revision' => ['type' => 'integer'],
                'status' => ['$ref' => '#/components/schemas/BiosProfileStatus'],
                'settings' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/BiosProfileTaskSettingResult']],
                'observedTargets' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/BiosProfileObservationProviderTarget']],
            ], ['revision', 'status', 'settings', 'observedTargets']),
            'BiosProfileTaskSettingResult' => self::_object([
                'id' => ['type' => 'string'],
                'mode' => ['$ref' => '#/components/schemas/BiosProfileMode'],
                'status' => ['$ref' => '#/components/schemas/BiosProfileSettingStatus'],
            ], ['id', 'mode', 'status']),
            'FirmwareMinimumList' => self::_object([
                'minimums' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/FirmwareMinimum']],
            ], ['minimums']),
            'FirmwareMinimum' => self::_object([
                'guid' => ['type' => 'string', 'format' => 'uuid'],
                'version' => ['type' => 'string'],
                'versionFormat' => ['type' => 'string'],
            ], ['guid', 'version', 'versionFormat']),
            'AgentSeatRemoval' => self::_object(
                [
                    'os' => [
                        'type' => 'string',
                        'description' => 'The operating system of the agent, as the agent reported it. An agent '
                            . 'that reported none has an empty text.',
                        'example' => 'linux',
                    ],
                ],
                ['os']
            ),
            'AgentEnrollmentApproval' => self::_object(
                [
                    'hostId' => [
                        'type' => 'integer',
                        'description' => 'The host of the computer, for a request that has no host because its MAC '
                            . 'addresses belong to several hosts. It must be one of these hosts, or the one host '
                            . 'that matches now. Leave it out for a request that has a host.',
                        'example' => 42,
                    ],
                ],
                []
            ),
            'AgentEnrollmentReopening' => self::_object(
                [
                    'decisionVersion' => [
                        'type' => 'string',
                        'description' => 'The decision version returned for this denied enrollment.',
                    ],
                ],
                ['decisionVersion']
            ),
            'AgentEnrollmentDecision' => self::_object(
                [
                    'id' => ['type' => 'integer', 'description' => 'The id of the request.'],
                    'hostId' => ['type' => 'integer', 'nullable' => true, 'description' => 'The host of the agent.'],
                    'state' => [
                        'type' => 'string',
                        'description' => '`issued` after approval, `denied` after denial, or `pending` after reopening.',
                    ],
                ],
                ['id', 'hostId', 'state']
            ),
            'ImageWimFile' => self::_object(
                [
                    'folder' => $text + ['description' => 'The folder of the image on the storage node.'],
                    'nodeName' => $text + ['description' => 'The storage node that holds the file.'],
                    'fileBytes' => ['type' => 'integer', 'minimum' => 0, 'description' => 'The size of image.wim.'],
                    'fileId' => $text + ['description' => 'Identifies the file that was read. Send it with the import. Do not parse it.'],
                    'index' => ['type' => 'integer', 'minimum' => 0, 'description' => 'The index that the image deploys. 0: the image has no imported file.'],
                    'editions' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/ImageWimEdition']],
                ],
                ['folder', 'nodeName', 'fileBytes', 'fileId', 'index', 'editions']
            ),
            'ImageWimEdition' => self::_object(
                [
                    'index' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The number to import.'],
                    'name' => $text + ['description' => 'The name in the file. Empty when it has none.'],
                    'edition' => $text + ['description' => 'The Windows edition id, for example `Professional`.'],
                    'architecture' => $text + ['description' => '`i386`, `x86_64` or `arm64`. Empty when the file names another one.'],
                    'appliedBytes' => ['type' => 'integer', 'minimum' => 0, 'description' => 'The size on the disk after a deploy.'],
                    'refusal' => $text + ['description' => 'Why this index cannot be imported. Empty when it can.'],
                ],
                ['index', 'name', 'edition', 'architecture', 'appliedBytes', 'refusal']
            ),
            'ImageWimImport' => self::_object(
                [
                    'index' => ['type' => 'integer', 'minimum' => 1, 'description' => 'An index of the file.', 'example' => 6],
                    'fileId' => $text + ['description' => 'The `fileId` of the read-wim answer. Recommended: the import is then refused with 409 when the folder or the file changed after the read.'],
                ],
                ['index']
            ),
            'ImageWimImported' => self::_object(
                [
                    'index' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The index that the image deploys now.'],
                    'name' => $text + ['description' => 'Its name in the file.'],
                    'appliedBytes' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The size on the disk after a deploy.'],
                    'generation' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The new generation of the image.'],
                ],
                ['index', 'name', 'appliedBytes', 'generation']
            ),
            'ImageWimEditionCreate' => self::_object(
                [
                    'name' => $text + ['description' => 'The name of the new image.', 'minLength' => 1, 'maxLength' => ImageGenerations::NAME_MAX, 'example' => 'Win11 Pro'],
                    'index' => ['type' => 'integer', 'minimum' => 1, 'description' => 'An index of the file.', 'example' => 6],
                ],
                ['name', 'index']
            ),
            'ImageWimEditionCreated' => self::_object(
                ['id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The id of the new image.']],
                ['id']
            ),
            'ImageEnginePreview' => self::_object(
                [
                    'from' => $engine + ['description' => 'The engine of the image now.'],
                    'to' => $engine + ['description' => 'The engine after the change.'],
                    'allowed' => ['type' => 'boolean', 'description' => 'True when the change can run. When hasData is true, the POST also needs deleteData.'],
                    'token' => $text + ['description' => 'Identifies the state that the preview saw. Send it with the change. Do not parse it. Empty when `allowed` is false.'],
                    'refusals' => ['type' => 'array', 'description' => 'Everything that stops the change.', 'items' => ['$ref' => '#/components/schemas/ImageEngineRefusal']],
                    'warnings' => ['type' => 'array', 'description' => 'What to check before the next capture. A warning stops nothing.', 'items' => $text],
                    'schedules' => ['type' => 'array', 'description' => 'The names of the active schedules that cannot run with the new engine.', 'items' => $text],
                    'notChecked' => ['type' => 'array', 'description' => 'The disabled storage nodes that FOG did not check. Old files can still be there. Delete them before you enable the node again.', 'items' => $text],
                    'hasData' => ['type' => 'boolean', 'description' => 'True when the image has files or archived generations.'],
                    'willDelete' => ['type' => 'array', 'description' => 'The folders that a change with `deleteData` deletes. Empty without the delete permission, and while `job` is there.', 'items' => ['$ref' => '#/components/schemas/ImageEngineDelete']],
                    'generations' => ['type' => 'array', 'description' => 'The archived generations that a change with `deleteData` deletes. Empty without the delete permission, and while `job` is there.', 'items' => ['type' => 'integer', 'minimum' => 1]],
                    'job' => ['$ref' => '#/components/schemas/ImageEngineJob', 'nullable' => true, 'description' => 'The change that deletes the data of the image now. null when there is none.'],
                ],
                ['from', 'to', 'allowed', 'token', 'refusals', 'warnings', 'schedules', 'notChecked', 'hasData', 'willDelete', 'generations', 'job']
            ),
            'ImageEngineDelete' => self::_object(
                [
                    'node' => $text + ['description' => 'The name of the storage node.'],
                    'folder' => $text + ['description' => 'The full path of the folder on it.'],
                    'outside' => ['type' => 'boolean', 'description' => 'True when the storage node is in no storage group of the image.'],
                ],
                ['node', 'folder', 'outside']
            ),
            'ImageEngineJob' => self::_object(
                [
                    'from' => $engine + ['description' => 'The engine of the image now.'],
                    'to' => $engine + ['description' => 'The engine after the change.'],
                    'state' => $text + ['description' => '`queued`, `files`, `archives`, `settling` or `failed`. A client must accept a state it does not know.', 'example' => 'files'],
                    'started' => ['type' => 'boolean', 'description' => 'True when FOG started to delete, so files can be gone.'],
                    'message' => $text + ['description' => 'What FOG does now, or why it waits or stopped.'],
                    'needsHelp' => ['type' => 'boolean', 'description' => 'True when the change stopped. Retry it or cancel it.'],
                    'createdBy' => $text + ['nullable' => true, 'description' => 'The user who started it. null when FOG has no record of it.'],
                    'created' => $text + ['format' => 'date-time', 'nullable' => true, 'description' => 'When it started. null when it is not known.'],
                    'updated' => $text + ['format' => 'date-time', 'nullable' => true, 'description' => 'When FOG last changed it. null when it is not known.'],
                    'canRetry' => ['type' => 'boolean', 'description' => 'Whether retry-engine-change can run now.'],
                    'canCancel' => ['type' => 'boolean', 'description' => 'Whether cancel-engine-change can run now.'],
                ],
                ['from', 'to', 'state', 'started', 'message', 'needsHelp', 'createdBy', 'created', 'updated', 'canRetry', 'canCancel']
            ),
            'ImageEngineJobAnswer' => self::_object(['job' => ['$ref' => '#/components/schemas/ImageEngineJob']], ['job']),
            'ImageEngineCanceled' => self::_object(
                [
                    'state' => ['type' => 'integer', 'description' => 'The new `dataState` of the image.'],
                    'deleted' => ['type' => 'boolean', 'description' => 'True when files can be gone.'],
                ],
                ['state', 'deleted']
            ),
            'ImageEngineRefusal' => self::_object(
                [
                    'code' => $text + ['description' => 'The kind of the refusal. A client must accept a code it does not know.', 'example' => 'protected'],
                    'text' => $text + ['description' => 'What stops the change, and what to do.'],
                ],
                ['code', 'text']
            ),
            'ImageEngineChange' => self::_object(
                [
                    'engine' => $engine + ['description' => 'The new engine.'],
                    'token' => $text + ['minLength' => 1, 'description' => 'The `token` of the preview-engine answer. The change is refused with a 409 when the image or a storage node changed after the preview.'],
                    'deleteData' => ['type' => 'boolean', 'default' => false, 'description' => 'True deletes the data of the image: its files on every storage node, and its archived generations. Send it only when `hasData` is true.'],
                ],
                ['engine', 'token']
            ),
            'ImageEngineChanged' => self::_object(
                [
                    'engine' => $engine + ['description' => 'The engine of the image now.'],
                    'from' => $engine + ['description' => 'The engine before the change.'],
                    'generation' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The new generation of the image.'],
                ],
                ['engine', 'from', 'generation']
            ),
            'ImagePools' => self::_object(
                [
                    'nodes' => ['type' => 'array', 'description' => 'The storage nodes of the image that the caller can see.', 'items' => ['$ref' => '#/components/schemas/ImagePoolNode']],
                    'job' => ['$ref' => '#/components/schemas/ImagePoolJob', 'nullable' => true, 'description' => 'The move that runs now. null when there is none that the caller can see.'],
                ],
                ['nodes', 'job']
            ),
            'ImagePoolNode' => self::_object(
                [
                    'id' => ['type' => 'integer', 'description' => 'The id of the storage node.'],
                    'name' => $text + ['description' => 'The name of the storage node.'],
                    'pool' => ['$ref' => '#/components/schemas/ImagePoolCurrent', 'description' => 'The storage pool that has the files now.'],
                    'targets' => ['type' => 'array', 'description' => 'The storage pools of this storage node where a move can go. Empty when the storage node is disabled, or when `pool.id` is null.', 'items' => ['$ref' => '#/components/schemas/ImagePool']],
                ],
                ['id', 'name', 'pool', 'targets']
            ),
            'ImagePoolCurrent' => self::_object(
                [
                    'id' => ['type' => 'integer', 'nullable' => true, 'description' => 'null for the own folder of the storage node when it has no record as a storage pool.'],
                    'path' => $text,
                ],
                ['id', 'path']
            ),
            'ImagePool' => self::_object(['id' => ['type' => 'integer'], 'path' => $text], ['id', 'path']),
            'ImagePoolMove' => self::_object(
                [
                    'nodeId' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The `id` of a node in the answer of `/images/{id}/pools`.'],
                    'poolId' => ['type' => 'integer', 'minimum' => 1, 'description' => 'The `id` of one of the `targets` of that node.'],
                ],
                ['nodeId', 'poolId']
            ),
            'ImagePoolJob' => self::_object(
                [
                    'nodeId' => ['type' => 'integer', 'description' => 'The id of the storage node.'],
                    'from' => ['$ref' => '#/components/schemas/ImagePool', 'description' => 'The storage pool that had the files at the start.'],
                    'to' => ['$ref' => '#/components/schemas/ImagePool', 'description' => 'The storage pool that gets the files.'],
                    'state' => $text + ['description' => '`queued`, `copying`, `staged`, `switched`, `retiring` or `failed`. A client must accept a state it does not know.', 'example' => 'copying'],
                    'message' => $text + ['description' => 'What FOG does now, or why it waits or stopped.'],
                    'needsHelp' => ['type' => 'boolean', 'description' => 'True when the move stopped, or when the new files are missing.'],
                    'folders' => ['type' => 'array', 'description' => 'The folders where files can stay after a cancel.', 'items' => ['$ref' => '#/components/schemas/ImagePoolFolder']],
                    'createdBy' => $text + ['nullable' => true, 'description' => 'The user who started it. null when FOG has no record of it.'],
                    'created' => $text + ['format' => 'date-time', 'nullable' => true, 'description' => 'When it started. null when it is not known.'],
                    'updated' => $text + ['format' => 'date-time', 'nullable' => true, 'description' => 'When FOG last changed it. null when it is not known.'],
                    'canRetry' => ['type' => 'boolean', 'description' => 'Whether retry-pool-move can run now.'],
                    'canCancel' => ['type' => 'boolean', 'description' => 'Whether cancel-pool-move can run now.'],
                ],
                ['nodeId', 'from', 'to', 'state', 'message', 'needsHelp', 'folders', 'createdBy', 'created', 'updated', 'canRetry', 'canCancel']
            ),
            'ImagePoolFolder' => self::_object(
                [
                    'path' => $text + ['description' => 'The full path of the folder on the storage node.'],
                    'incomplete' => ['type' => 'boolean', 'description' => 'True when FOG started to delete the folder, so files can be gone.'],
                ],
                ['path', 'incomplete']
            ),
            'ImagePoolJobAnswer' => self::_object(['job' => ['$ref' => '#/components/schemas/ImagePoolJob']], ['job']),
            'ImagePoolCanceled' => self::_object(
                ['folders' => ['type' => 'array', 'description' => 'The folders where files can stay. FOG does not delete them.', 'items' => ['$ref' => '#/components/schemas/ImagePoolFolder']]],
                ['folders']
            ),
            'OpenApiDocument' => ['type' => 'object', 'description' => 'An OpenAPI 3.1 document.'],
            'SnapinFilesUpload' => self::_object(
                [
                    V2Service::UPLOAD_FIELD . '[]' => [
                        'type' => 'array',
                        'minItems' => 1,
                        'items' => ['type' => 'string', 'format' => 'binary'],
                        'description' => 'One or more files.',
                    ],
                    V2Service::UPLOAD_FIELD => [
                        'type' => 'string',
                        'format' => 'binary',
                        'description' => 'One file.',
                    ],
                ],
                []
            ) + ['description' => 'One of the two properties.', 'minProperties' => 1, 'maxProperties' => 1],
            'ProblemCode' => [
                'type' => 'string',
                'description' => 'The code of a problem. The list is open: a newer server or a '
                    . 'plugin can answer a code that is not here, so a client must accept it.',
                'enum' => ProblemCode::all(true),
            ],
            'StartedTask' => self::_object(['id' => ['type' => 'integer'], 'url' => $text], ['id', 'url']),
            // Every errors[].code is a code of the registry too.
            'ProblemField' => self::_object(
                [
                    'field' => $text,
                    'code' => ['$ref' => '#/components/schemas/ProblemCode'],
                    'message' => $text,
                ],
                ['field', 'code', 'message']
            ),
            'Problem' => [
                'type' => 'object',
                'description' => 'An RFC 9457 problem. A program branches on `code`.',
                'required' => ['type', 'title', 'status', 'detail', 'instance', 'code'],
                'properties' => [
                    'type' => $text,
                    'title' => $text,
                    'status' => ['type' => 'integer', 'format' => 'int32'],
                    'detail' => $text,
                    'instance' => ['type' => 'string', 'description' => 'urn:fog:request: and the request id.'],
                    'code' => ['$ref' => '#/components/schemas/ProblemCode'],
                    'traceId' => ['type' => 'string', 'description' => 'The trace id the request sent.'],
                    'errors' => [
                        'type' => 'array',
                        'items' => ['$ref' => '#/components/schemas/ProblemField'],
                    ],
                ],
            ],
        ] + self::_filterSchemas();
    }

    /**
     * The closed version-1 export schemas, derived from the wire allowlist.
     *
     * @return void
     */
    private static function _peerExportSchemas(string $class, string $name, array &$schemas): void
    {
        $fields = [];
        foreach (array_keys(V2PeerExport::fields($class)) as $field) {
            if (in_array($field, V2PeerExport::INTEGER_FIELDS, true)) {
                $fields[$field] = ['type' => 'integer', 'minimum' => 1];
            } elseif (in_array($field, V2PeerExport::BOOLEAN_FIELDS, true)) {
                $fields[$field] = ['type' => 'boolean'];
            } elseif (V2PeerExport::COLLECTED === $field) {
                $fields[$field] = [
                    'type' => 'string', 'format' => 'date-time', 'nullable' => true,
                    'description' => 'When the computer last reported its hardware to this server, in UTC. '
                        . 'The agent sends its hardware when it changes or when the server asks, so an old time '
                        . 'does not mean that the host is gone. '
                        . 'A change of a tag or of the firmware identity does not move it. '
                        . 'It is null when this server has no such report.',
                ];
            } else {
                $fields[$field] = ['type' => 'string'];
            }
        }
        if ('groupassociation' === $class) {
            $server = ['type' => 'string', 'pattern' => '^[0-9a-f]{32}$', 'example' => str_repeat('a', 32)];
            $fields = [
                'id' => ['type' => 'integer', 'minimum' => 1],
                'ownerServerId' => $server,
            ];
            foreach (['group', 'host'] as $type) {
                $reference = 'PeerExportGroupMembership' . ucfirst($type);
                $schemas[$reference . 'Type'] = ['type' => 'string', 'enum' => [$type]];
                $schemas[$reference] = self::_object([
                    'serverId' => $server,
                    'type' => ['$ref' => '#/components/schemas/' . $reference . 'Type'],
                    'id' => ['type' => 'integer', 'minimum' => 1],
                ], ['serverId', 'type', 'id']);
                $fields[$type] = ['$ref' => '#/components/schemas/' . $reference];
            }
        }
        $record = 'PeerExport' . $name;
        $schemas[$record] = self::_object($fields, array_keys($fields));
        $page = [
            'version' => ['$ref' => '#/components/schemas/PeerExportVersion'],
            'serverId' => [
                'type' => 'string', 'pattern' => '^[0-9a-f]{32}$',
                'example' => '21111111111111111111111111111112',
                'description' => 'The persistent origin ID of this server. Together with the collection and row ID, it identifies a record.',
            ],
            'data' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/' . $record]],
            'page' => ['$ref' => '#/components/schemas/Page'],
            'links' => ['$ref' => '#/components/schemas/PageLinks'],
        ];
        $schemas[$record . 'Page'] = self::_object($page, array_keys($page));
        $observationVersion = ['$ref' => '#/components/schemas/PeerInventoryObservationVersion'];
        if ('host' === $class) {
            $schemas[$record . 'Page']['properties']['inventoryObservations'] = $observationVersion;
            $schemas['PeerImageAssignmentVersion'] = ['type' => 'integer', 'enum' => [1]];
            $schemas[$record . 'Page']['properties']['imageAssignments'] = [
                '$ref' => '#/components/schemas/PeerImageAssignmentVersion',
            ];
            $schemas['PeerExportHostImageAssignment'] = self::_object([
                'id' => ['type' => 'integer', 'minimum' => 1],
                'generation' => ['type' => 'integer', 'minimum' => 0],
            ], ['id', 'generation']) + [
                'description' => 'An image ID in the source server namespace and its current generation.',
            ];
            // The null belongs to the property: an SDK generator makes no type
            // of a named object that can itself be null.
            $schemas[$record]['properties']['imageAssignment'] = [
                '$ref' => '#/components/schemas/PeerExportHostImageAssignment',
                'nullable' => true,
                'description' => 'null means the host explicitly has no image assignment.',
            ];
            $schemas['PeerHostSettingsVersion'] = ['type' => 'integer', 'enum' => [1]];
            $schemas[$record . 'Page']['properties']['hostSettings'] = [
                '$ref' => '#/components/schemas/PeerHostSettingsVersion',
            ];
            $settings = array_keys(V2PeerExport::hostSettingsFields());
            $schemas['PeerExportHostSettings'] = self::_object(
                array_fill_keys($settings, ['type' => 'string']),
                $settings
            ) + [
                'description' => 'The deployment settings of the host. An empty string means that the setting is not set.',
            ];
            $schemas[$record]['properties']['settings'] = ['$ref' => '#/components/schemas/PeerExportHostSettings'];
            $schemas['PeerSnapinAssignmentVersion'] = ['type' => 'integer', 'enum' => [1]];
            $schemas[$record . 'Page']['properties']['snapinAssignments'] = [
                '$ref' => '#/components/schemas/PeerSnapinAssignmentVersion',
            ];
            $schemas[$record]['properties']['snapinAssignmentIds'] = [
                'type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1],
                'description' => 'Source Snapin IDs in run order. An empty list means no assignments. '
                    . 'The list is omitted when it is unavailable or incomplete.',
            ];
            $schemas['PeerExportHostSnapinHostType'] = ['type' => 'string', 'enum' => ['host']];
            $schemas['PeerExportHostSnapinHost'] = self::_object([
                'serverId' => $page['serverId'],
                'type' => ['$ref' => '#/components/schemas/PeerExportHostSnapinHostType'],
                'id' => ['type' => 'integer', 'minimum' => 1],
            ], ['serverId', 'type', 'id']);
            $schemas[$record]['properties']['snapinHost'] = ['$ref' => '#/components/schemas/PeerExportHostSnapinHost'];
            $schemas['PeerPrinterAssignmentVersion'] = ['type' => 'integer', 'enum' => [1]];
            $schemas[$record . 'Page']['properties']['printerAssignments'] = [
                '$ref' => '#/components/schemas/PeerPrinterAssignmentVersion',
            ];
            $schemas[$record]['properties']['printerAssignmentIds'] = [
                'type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1], 'uniqueItems' => true,
                'description' => 'Source printer IDs for visible direct local associations. The list is omitted when unavailable.',
            ];
            $schemas['PeerExportHostPrinterHost'] = self::_object([
                'serverId' => $page['serverId'],
                'type' => ['$ref' => '#/components/schemas/PeerExportHostSnapinHostType'],
                'id' => ['type' => 'integer', 'minimum' => 1],
            ], ['serverId', 'type', 'id']);
            $schemas[$record]['properties']['printerHost'] = ['$ref' => '#/components/schemas/PeerExportHostPrinterHost'];
        }
        if ('inventory' === $class) {
            $hardware = array_intersect_key($fields, V2PeerExport::hardwareFields());
            $server = ['type' => 'string', 'pattern' => '^[0-9a-f]{32}$', 'example' => str_repeat('a', 32)];
            $schemas['PeerInventoryObservationVersion'] = ['type' => 'integer', 'enum' => [1]];
            $schemas['PeerInventoryObservationHostType'] = ['type' => 'string', 'enum' => ['host']];
            $schemas['PeerInventoryObservationHost'] = self::_object([
                'serverId' => $server,
                'type' => ['$ref' => '#/components/schemas/PeerInventoryObservationHostType'],
                'id' => $fields['id'],
            ], ['serverId', 'type', 'id']);
            $schemas['PeerInventoryObservationHardware'] = self::_object($hardware, []) + ['minProperties' => 1];
            $schemas['PeerInventoryObservation'] = self::_object([
                'id' => $fields['id'],
                'host' => ['$ref' => '#/components/schemas/PeerInventoryObservationHost'],
                'observerServerId' => $server,
                V2PeerExport::COLLECTED => ['type' => 'string', 'format' => 'date-time'],
                'hardware' => ['$ref' => '#/components/schemas/PeerInventoryObservationHardware'],
            ], ['id', 'host', 'observerServerId', V2PeerExport::COLLECTED, 'hardware']);
            $page['inventoryObservations'] = $observationVersion;
            $page['data']['items'] = ['$ref' => '#/components/schemas/PeerInventoryObservation'];
            $schemas['PeerInventoryObservationPage'] = self::_object($page, array_keys($page));
            // Not oneOf: a page is open, so an empty one fits both.
            $schemas['PeerExportInventoryResponse'] = [
                'anyOf' => [
                    ['$ref' => '#/components/schemas/' . $record . 'Page'],
                    ['$ref' => '#/components/schemas/PeerInventoryObservationPage'],
                ],
            ];
        }
    }
    /**
     * The parameters more than one operation has.
     *
     * @return array
     */
    private static function _parameters()
    {
        $header = static function ($name, $text, array $limit = []) {
            return ['name' => $name, 'in' => 'header', 'description' => $text, 'schema' => ['type' => 'string'] + $limit];
        };

        return [
            'Id' => [
                'name' => 'id',
                'in' => 'path',
                'required' => true,
                'schema' => ['type' => 'integer', 'minimum' => 1],
            ],
            'ProfileId' => ['name' => 'profileId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer', 'minimum' => 1]],
            'RevisionId' => ['name' => 'revisionId', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer', 'minimum' => 1]],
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
                'description' => 'nextCursor or prevCursor of an earlier page. It works only with the same filter, sort and fields as that page: another query answers 422. The limit can change.',
                'schema' => ['type' => 'string', 'maxLength' => RouteQuery::SEALED_CURSOR_MAX],
            ],
            'IdempotencyKey' => $header(
                'Idempotency-Key',
                'Makes a retry safe: the same key and request answers the first answer again for 24 hours. A caller with other permissions, sites or token scopes gets a 422. '
                . 'A repeat gets a 409 while the first request runs. It also gets one when that request changed something and ended without an answer. '
                . 'A 5xx with `Idempotent-Replayed` comes from a request that had changed something. Read the object, then use a new key. '
                . 'After any other 5xx, repeat the request with the same key.',
                ['maxLength' => Idempotency::MAX_KEY]
            ),
            'IfMatch' => $header('If-Match', 'The `etag` field of the version to change, as it is in the body. Another version answers 412, and so does a weak tag. A web server can change the ETag header when it compresses an answer, so do not send that one.'),
            'IfNoneMatch' => $header('If-None-Match', 'The ETag a client holds. The same version answers 304.'),
            'TaskConfirmation' => $header(
                'FOG-Task-Confirmation',
                'The cancelConfirmation from the reviewed task conflict. A changed task answers 409 and must be confirmed again.'
            ),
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
            'ETag' => $header('The version of the object. A web server can change it when it compresses the answer: the `etag` field of the body is the one to send in If-Match.'),
            'Location' => $header('The path of the new object.'),
            'CacheControl' => $header('`no-store`: the answer holds a secret.'),
            'RequestId' => $header('The id of this request, for support.'),
            'Stability' => $header('`stable`: version 2 changes by additions, and the release notes name each bug fix that changes an answer.'),
            'WWWAuthenticate' => $header('`Bearer`. With `error="invalid_token"` when a token was sent and refused (RFC 6750 section 3).'),
            'RetryAfter' => [
                'description' => 'Seconds to wait before the same request is tried again.',
                'schema' => ['type' => 'integer'],
            ],
            'RateLimitPolicy' => $header(
                'The limit the request counted against, as "<name>";q=<quota>;w=<window in seconds>. '
                . 'Sent when the rate limit is on and the request was counted: a 403 or 503 '
                . 'from before the count has none.'
            ),
            'RateLimit' => $header(
                'What is left of the limit, as "<name>";r=<remaining>;t=<seconds until it resets>. '
                . 'Sent when the rate limit is on and the request was counted: a 403 or 503 '
                . 'from before the count has none.'
            ),
            'IdempotentReplayed' => $header(
                '`true` when this is the stored answer of an earlier request with the same '
                . 'Idempotency-Key, and this request ran nothing.'
            ),
        ];
    }
}
