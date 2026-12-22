<?php
/**
 * The v2 classes and actions that v1 serves by fixed routes.
 *
 * PHP version 7.4+
 *
 * @category V2Service
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

use FOG\Audit\Audit;
use FOG\Base\FOGBase;
use FOG\Exception\WebhookProblem;
use FOG\Util\ImageIntegrity;
use FOG\Webhook\Endpoints;

/**
 * The service classes of V2Routes::SERVICES (ADR 0050).
 *
 * A webhook or an image generation has a model, but v1 has no generic route
 * for it: a service writes it, with rules of its own. v2 reads such a class
 * as it reads every other one. This class holds what differs: the fields v2
 * shows, the values that are not the stored ones, and the writes.
 *
 * @category V2Service
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class V2Service extends FOGBase
{
    /**
     * The fields of each class that v2 shows, and who writes them. A field
     * that is not here is not in the answer and not in the document, so a new
     * column stays inside until someone adds it.
     */
    const SHOWN = [
        'webhookendpoint' => [
            'id' => V2Entity::READ_ONLY,
            'ownerID' => V2Entity::READ_ONLY,
            'name' => V2Entity::WRITABLE,
            'url' => V2Entity::WRITABLE,
            'events' => V2Entity::WRITABLE,
            'enabled' => V2Entity::WRITABLE,
            'paused' => V2Entity::WRITABLE,
            'deadCount' => V2Entity::READ_ONLY,
            'prevSecretExpires' => V2Entity::READ_ONLY,
            'createdTime' => V2Entity::READ_ONLY,
            'createdBy' => V2Entity::READ_ONLY,
        ],
        'webhookdelivery' => [
            'id' => V2Entity::READ_ONLY,
            'eventID' => V2Entity::READ_ONLY,
            'endpointID' => V2Entity::READ_ONLY,
            'state' => V2Entity::READ_ONLY,
            'attempts' => V2Entity::READ_ONLY,
            'nextAttempt' => V2Entity::READ_ONLY,
            'createdTime' => V2Entity::READ_ONLY,
        ],
        'webhookattempt' => [
            'id' => V2Entity::READ_ONLY,
            'deliveryID' => V2Entity::READ_ONLY,
            'time' => V2Entity::READ_ONLY,
            'status' => V2Entity::READ_ONLY,
            'durationMs' => V2Entity::READ_ONLY,
            'response' => V2Entity::READ_ONLY,
            'error' => V2Entity::READ_ONLY,
        ],
        'webhookevent' => [
            'id' => V2Entity::READ_ONLY,
            'uuid' => V2Entity::READ_ONLY,
            'taskID' => V2Entity::READ_ONLY,
            'wireName' => V2Entity::READ_ONLY,
            'occurredAt' => V2Entity::READ_ONLY,
        ],
        'imagearchive' => [
            'id' => V2Entity::READ_ONLY,
            'imageID' => V2Entity::READ_ONLY,
            'generation' => V2Entity::READ_ONLY,
            'nodeID' => V2Entity::READ_ONLY,
            'state' => V2Entity::READ_ONLY,
            'bytes' => V2Entity::READ_ONLY,
            'created' => V2Entity::READ_ONLY,
            'protected' => V2Entity::WRITABLE,
            'label' => V2Entity::WRITABLE,
        ],
        'imagerestore' => [
            'id' => V2Entity::READ_ONLY,
            'sourceImageID' => V2Entity::CREATE_ONLY,
            'generation' => V2Entity::CREATE_ONLY,
            'newImageID' => V2Entity::READ_ONLY,
            'state' => V2Entity::READ_ONLY,
            'checked' => V2Entity::READ_ONLY,
            'message' => V2Entity::READ_ONLY,
            'created' => V2Entity::READ_ONLY,
        ],
        'imageverification' => [
            'id' => V2Entity::READ_ONLY,
            'imageID' => V2Entity::READ_ONLY,
            'nodeID' => V2Entity::READ_ONLY,
            'generation' => V2Entity::READ_ONLY,
            'state' => V2Entity::READ_ONLY,
            'requestedAt' => V2Entity::READ_ONLY,
            'lastAttempt' => V2Entity::READ_ONLY,
            'lastSuccess' => V2Entity::READ_ONLY,
            'lastSuccessGeneration' => V2Entity::READ_ONLY,
            'readAt' => V2Entity::READ_ONLY,
            'repairAt' => V2Entity::READ_ONLY,
            'repairAttempts' => V2Entity::READ_ONLY,
            'duration' => V2Entity::READ_ONLY,
            'failures' => V2Entity::READ_ONLY,
            'message' => V2Entity::READ_ONLY,
        ],
    ];
    /**
     * The fields a create must send, besides a reference that is NOT NULL.
     */
    const REQUIRED = ['imagerestore' => ['generation']];
    /**
     * The multipart field of an upload, and the one the v1 service reads.
     */
    const UPLOAD_FIELD = 'snapinFiles';
    const UPLOAD_SOURCE = 'snapinfiles';
    /**
     * The object of /server-information: name => [JSON type, the key of
     * RouteSystem::whoami(), or null for a value of its own].
     */
    const SERVER_INFORMATION = [
        'version' => ['string', null],
        'ip' => ['string', 'NET_fog_server_ip'],
        'hostname' => ['string', 'NET_hostname'],
        'osName' => ['string', 'FOG_os_name'],
        'installType' => ['string', 'FOG_install_type'],
    ];
    /**
     * The fields whose answer is not the stored value: key => its schema, or
     * null for the type of the column with null for "not shown".
     *
     * No request can filter or sort by one. It would test the stored value,
     * and the count of the rows would show what the answer hides.
     *
     * @param string $class The lowercased class.
     *
     * @return array
     */
    public static function computed($class)
    {
        switch ($class) {
            case 'webhookendpoint':
                return [
                    'events' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'description' => 'The events to send. An empty list is every event.',
                    ],
                    'prevSecretExpires' => null,
                ];
            case 'webhookattempt':
                return ['response' => null, 'error' => null];
            case 'imageverification':
                return [
                    'state' => [
                        'type' => 'string',
                        'enum' => array_keys(ImageIntegrity::API_STATES),
                    ],
                    'failures' => [
                        'type' => 'object',
                        'description' => 'The files that failed. `items` holds the first '
                            . ImageIntegrity::MAX_FAILURES . '; `count` counts all of them.',
                        'properties' => [
                            'count' => ['type' => 'integer', 'minimum' => 0],
                            'items' => [
                                'type' => 'array',
                                'items' => [
                                    'type' => 'object',
                                    'properties' => [
                                        'path' => ['type' => 'string'],
                                        'problem' => ['type' => 'string'],
                                    ],
                                    'required' => ['path', 'problem'],
                                    'additionalProperties' => false,
                                ],
                            ],
                        ],
                        'required' => ['count', 'items'],
                        'additionalProperties' => false,
                    ],
                ];
        }

        return [];
    }
    /**
     * Puts the computed values in stored rows.
     *
     * @param string $class The lowercased class.
     * @param array  $rows  The rows, keyed by the model's names.
     *
     * @return array
     */
    public static function shape($class, array $rows)
    {
        switch ($class) {
            case 'webhookendpoint':
                foreach ($rows as &$row) {
                    $events = json_decode((string)$row['events'], true);
                    $row['events'] = is_array($events) ? array_values($events) : [];
                    $row['prevSecretExpires'] = Endpoints::overlapUntil(
                        $row['prevSecretEnc'],
                        $row['prevSecretExpires']
                    );
                }
                break;
            case 'webhookattempt':
                if (!Endpoints::maySeeSnippet()) {
                    foreach ($rows as &$row) {
                        $row['response'] = $row['error'] = null;
                    }
                }
                break;
            case 'webhookevent':
                // A test event has a random negative number: no task has it.
                foreach ($rows as &$row) {
                    $row['taskID'] = (int)$row['taskID'] > 0 ? $row['taskID'] : null;
                }
                break;
            case 'imageverification':
                $current = self::_generations(array_column($rows, 'imageID'));
                $cutoff = ImageIntegrity::validCutoff();
                foreach ($rows as &$row) {
                    $state = ImageIntegrity::derive(
                        $row['state'],
                        (int)$row['generation'],
                        $current[(int)$row['imageID']] ?? 0,
                        $row['readAt'],
                        $cutoff
                    );
                    $row['state'] = ImageIntegrity::apiRows([['state' => $state]])[0]['state'];
                    list($count, $items) = ImageIntegrity::decodeFailures($row['failures']);
                    $row['failures'] = ['count' => $count, 'items' => $items];
                }
                break;
        }

        return $rows;
    }
    /**
     * The current generation of some images: id => generation.
     *
     * @param array $ids The image ids.
     *
     * @return array
     */
    private static function _generations(array $ids)
    {
        $ids = array_unique(array_map('intval', $ids));
        if (!count($ids)) {
            return [];
        }
        $rows = (array)self::$DB->query(
            'SELECT `imageID`, `imageGeneration` FROM `images` WHERE `imageID` IN (' . implode(',', $ids) . ')'
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();

        return array_map('intval', array_column($rows, 'imageGeneration', 'imageID'));
    }
    /**
     * Makes an object of a service class.
     *
     * @param string $class The lowercased class.
     * @param object $body  What V2Entity::body() answered.
     *
     * @return int The new id.
     */
    public static function create($class, $body)
    {
        if ('imagerestore' !== $class) {
            throw new \LogicException('v2 makes no ' . $class);
        }
        try {
            return (int)RouteImages::imageRestore($body->sourceImageID, $body->generation)['restoreID'];
        } catch (RouteProblem $e) {
            // The image was checked, so what is missing is the generation.
            if (HTTPResponseCodes::HTTP_NOT_FOUND !== $e->getCode()) {
                throw $e;
            }
            throw self::_fieldRefusal('generation', $e);
        }
    }
    /**
     * Writes a checked body to an object of a service class.
     *
     * @param string $class  The lowercased class.
     * @param object $entity The stored object.
     * @param object $body   What V2Entity::body() answered: changed fields.
     *
     * @return void
     */
    public static function update($class, $entity, $body)
    {
        if ('webhookendpoint' === $class) {
            self::_webhook(static function () use ($entity, $body) {
                Endpoints::update($entity->get('id'), (array)$body);
            });

            return;
        }
        if ('imagearchive' !== $class) {
            throw new \LogicException('v2 changes no ' . $class);
        }
        if (isset($body->protected)) {
            $body->protected = (bool)$body->protected;
        }
        RouteRequest::useBody($body);
        try {
            RouteImages::imageGenerationUpdate($entity->get('imageID'), $entity->get('generation'));
        } catch (RouteProblem $e) {
            // protected is a boolean here, so a 400 is about the label.
            if (HTTPResponseCodes::HTTP_BAD_REQUEST !== $e->getCode()) {
                throw $e;
            }
            throw self::_fieldRefusal('label', $e);
        }
    }
    /**
     * Deletes an object of a service class.
     *
     * @param string $class  The lowercased class.
     * @param object $entity The stored object.
     *
     * @return array [status, body or null, header lines]
     */
    public static function delete($class, $entity)
    {
        if ('webhookendpoint' === $class) {
            self::_webhook(static function () use ($entity) {
                Endpoints::delete($entity->get('id'));
            });

            return [HTTPResponseCodes::HTTP_NO_CONTENT, null, []];
        }
        if ('imagearchive' !== $class) {
            throw new \LogicException('v2 deletes no ' . $class);
        }
        RouteImages::imageGenerationDelete($entity->get('imageID'), $entity->get('generation'));

        return self::_accepted($class, $entity->get('id'));
    }
    /**
     * Runs one action on an object the caller may see.
     *
     * @param string $op     The operation of V2Routes::all().
     * @param object $entity The object.
     *
     * @return array [status, body or null, header lines]
     */
    public static function action($op, $entity)
    {
        $id = (int)$entity->get('id');
        switch ($op) {
            case 'test':
                $delivery = self::_webhook(static function () use ($id) {
                    return Endpoints::testSend($id);
                });

                return self::_accepted('webhookdelivery', $delivery, true);
            case 'redeliver':
                self::_webhook(static function () use ($id) {
                    Endpoints::redeliver($id);
                });

                return self::_accepted('webhookdelivery', $id);
            case 'verify':
                ImageIntegrity::request($id);
                Audit::record(ImageIntegrity::requestAuditRow($id, $entity->get('name')));

                return [HTTPResponseCodes::HTTP_ACCEPTED, null, []];
            case 'install':
                try {
                    RouteSystem::pluginInstall($id);
                } catch (RouteProblem $e) {
                    // The request is right: the state of the plugin refuses it.
                    if (HTTPResponseCodes::HTTP_BAD_REQUEST !== $e->getCode()) {
                        throw $e;
                    }
                    throw RouteProblem::coded(HTTPResponseCodes::HTTP_CONFLICT, 'request.conflict', self::_text($e));
                }

                return [
                    HTTPResponseCodes::HTTP_SUCCESS,
                    V2Entity::one('plugin', RouteRead::_newEntity('plugin', $id)),
                    []
                ];
            case 'uploadSnapinFiles':
                $files = $_FILES[self::UPLOAD_FIELD] ?? [];
                if (!is_array($files['name'] ?? null) || '' === implode('', $files['name'])) {
                    throw V2Entity::refuse([
                        V2Entity::fieldError(self::UPLOAD_FIELD, 'validation.required', _('Send one or more files in this multipart field.'))
                    ]);
                }
                $_FILES[self::UPLOAD_SOURCE] = $files;
                try {
                    RouteEntityWrite::uploadSnapinFiles($id);
                } catch (RouteProblem $e) {
                    if (HTTPResponseCodes::HTTP_BAD_REQUEST !== $e->getCode()) {
                        throw $e;
                    }
                    throw self::_fieldRefusal(self::UPLOAD_FIELD, $e);
                }

                return [HTTPResponseCodes::HTTP_NO_CONTENT, null, []];
        }

        throw new \LogicException('no v2 operation ' . $op);
    }
    /**
     * The facts of the server that answers. A fact it does not know is null.
     *
     * @return array
     */
    public static function serverInformation()
    {
        $facts = RouteSystem::whoami();
        $out = [];
        foreach (self::SERVER_INFORMATION as $name => $source) {
            $value = null === $source[1] ? FOG_VERSION : (string)$facts[$source[1]];
            $out[$name] = '' === $value ? null : $value;
        }

        return $out;
    }
    /**
     * A 202 with the object the server works on.
     *
     * @param string $class The lowercased class.
     * @param int    $id    The id.
     * @param bool   $made  Whether the request made the object.
     *
     * @return array [status, body, header lines]
     */
    private static function _accepted($class, $id, $made = false)
    {
        return [
            HTTPResponseCodes::HTTP_ACCEPTED,
            V2Entity::one($class, RouteRead::_newEntity($class, $id)),
            $made ? ['Location: ' . V2Router::base() . V2Routes::pathOf($class) . '/' . (int)$id] : []
        ];
    }
    /**
     * Calls the webhook service and turns its refusal into a v2 one.
     *
     * @param callable $work The call.
     *
     * @return mixed What the call returned.
     */
    private static function _webhook(callable $work)
    {
        try {
            return $work();
        } catch (WebhookProblem $e) {
            if (HTTPResponseCodes::HTTP_NOT_FOUND === $e->status) {
                throw new RouteProblem($e->status, Problem::notFound(Problem::entity()));
            }
            if ('' !== $e->field) {
                throw V2Entity::refuse([
                    V2Entity::fieldError(V2Name::field($e->field), $e->problemCode, $e->getMessage())
                ]);
            }
            throw RouteProblem::coded($e->status, $e->problemCode, $e->getMessage());
        }
    }
    /**
     * A 422 on one field, with the text of a refusal that names none.
     *
     * @param string       $name The v2 field.
     * @param RouteProblem $e    The refusal.
     *
     * @return RouteProblem
     */
    private static function _fieldRefusal($name, RouteProblem $e)
    {
        return V2Entity::refuse([V2Entity::fieldError($name, 'validation.invalid', self::_text($e))]);
    }
    /**
     * The sentence of a refusal.
     *
     * @param RouteProblem $e The refusal.
     *
     * @return string
     */
    private static function _text(RouteProblem $e)
    {
        return (string)(json_decode((string)$e->body(), true)['error'] ?? '');
    }
}
