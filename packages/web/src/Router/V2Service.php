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

use FOG\Agent\Token;
use FOG\Audit\Audit;
use FOG\Base\FOGBase;
use FOG\Exception\WebhookProblem;
use FOG\Items\BootPin;
use FOG\Items\HardwareModelRule;
use FOG\Items\Plugin;
use FOG\Util\ImageIntegrity;
use FOG\Util\FirmwareCompliance;
use FOG\Util\ImagingEngine;
use FOG\Util\UploadLimit;
use FOG\Util\WimEdition;
use FOG\Webhook\Endpoints;
use FOG\Webhook\EventBody;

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
            'apiVersion' => V2Entity::WRITABLE,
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
        // The part of the create answer that is not the PIN.
        'bootpin' => [
            'id' => V2Entity::READ_ONLY,
            'expires' => V2Entity::READ_ONLY,
        ],
        // The rows of FOG\Agent\Token::rows(): never the hash.
        'agentenrolltoken' => [
            'id' => V2Entity::READ_ONLY,
            'name' => V2Entity::CREATE_ONLY,
            'uses' => V2Entity::CREATE_ONLY,
            'expires' => V2Entity::CREATE_ONLY,
            'createdBy' => V2Entity::READ_ONLY,
            'created' => V2Entity::READ_ONLY,
        ],
        // The rows of RouteAgent::pendingEnrollments(): never the request (csr)
        // or the certificate.
        'agentenrollment' => [
            'id' => V2Entity::READ_ONLY,
            'hostID' => V2Entity::READ_ONLY,
            'hostname' => V2Entity::READ_ONLY,
            'os' => V2Entity::READ_ONLY,
            'arch' => V2Entity::READ_ONLY,
            'agentVersion' => V2Entity::READ_ONLY,
            'remoteIP' => V2Entity::READ_ONLY,
            'reason' => V2Entity::READ_ONLY,
            'fingerprint' => V2Entity::READ_ONLY,
            'identity' => V2Entity::READ_ONLY,
            'created' => V2Entity::READ_ONLY,
            'updated' => V2Entity::READ_ONLY,
            'state' => V2Entity::READ_ONLY,
            'decided' => V2Entity::READ_ONLY,
            'decisionVersion' => V2Entity::READ_ONLY,
        ],
    ];
    /**
     * The fields a create must send, besides a reference that is NOT NULL. A
     * class that is not here needs the ones its model does.
     */
    const REQUIRED = [
        'webhookendpoint' => ['url'],
        'imagerestore' => ['generation'],
        'agentenrolltoken' => ['name', 'expires'],
    ];
    /**
     * The model fields that a list does not read. Anyone can send a request
     * with 64 KB in the csr and in the identity (#4519). No answer shows the
     * csr or the cert. enrollments() reads the identities in blocks.
     */
    const UNREAD = ['agentenrollment' => ['csr', 'cert', 'identity']];
    /**
     * The member of each create or action that answers a secret.
     */
    const SECRETS = ['webhookendpoint' => 'secret', 'bootpin' => 'pin', 'agentenrolltoken' => 'token'];
    /**
     * The body of POST /boot-pins: name => JSON type. One of PIN_TARGETS says
     * what the PIN is for, and names the class of the id.
     */
    const PIN_FIELDS = [
        'imageId' => 'integer',
        'multicastSessionId' => 'integer',
        'minutes' => 'integer',
        'unattended' => 'boolean',
    ];
    const PIN_TARGETS = ['imageId', 'multicastSessionId'];
    /**
     * The multipart field of an upload, and the one the v1 service reads.
     */
    const UPLOAD_FIELD = 'snapinFiles';
    const UPLOAD_SOURCE = 'snapinfiles';
    /**
     * The object of /server-information, all text: name => the key of
     * RouteSystem::whoami(), or null for the version.
     */
    const SERVER_INFORMATION = [
        'version' => null,
        'ip' => 'NET_fog_server_ip',
        'hostname' => 'NET_hostname',
        'osName' => 'FOG_os_name',
        'installType' => 'FOG_install_type',
    ];
    /**
     * The fields whose answer is not the stored value: key => its schema, or
     * null for the type of the column with null for "not shown". A key that is
     * no field of the model has no column at all.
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
            case 'image':
                return ['captureFacts' => OpenAPI::captureFacts(true)];
            case 'plugin':
                return ['icon' => null];
            case 'webhookendpoint':
                return [
                    'events' => [
                        'type' => 'array',
                        'items' => ['type' => 'string'],
                        'description' => 'The events to send. An empty list is every event.',
                    ],
                    'prevSecretExpires' => null,
                ];
            case 'hardwaremodelrule':
                return [
                    'conditions' => OpenAPI::ruleConditions(
                        'null or an empty list removes them. A PATCH that leaves the field out keeps '
                        . 'them. Conditions that cannot be read go only with an empty list or a new one.'
                    ),
                ];
            case 'webhookattempt':
                return ['response' => null, 'error' => null];
            case 'webhookevent':
                return ['taskID' => null];
            case 'agentenrolltoken':
                return [
                    'uses' => null,
                    'state' => [
                        'type' => 'string',
                        'description' => 'Whether the token still approves a sign-up.',
                    ],
                ];
            case 'agentenrollment':
                return [
                    'decisionVersion' => [
                        'type' => 'string',
                        'nullable' => true,
                        'description' => 'The version of the denial. Send it when reopening this request.',
                    ],
                    'identity' => [
                        'type' => 'object',
                        'additionalProperties' => true,
                        'description' => 'What the agent says about its computer. The agent chooses the members, '
                            . 'so nothing here is proved.',
                    ],
                    'conflictHosts' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => ['id' => ['type' => 'integer'], 'name' => ['type' => 'string']],
                            'required' => ['id', 'name'],
                            'additionalProperties' => false,
                        ],
                        'description' => 'The other hosts that have a MAC address of this computer, when that is why '
                            . 'the request waits. A host you may not see is not here, so the list can be empty.',
                    ],
                ];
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
     * @param string     $class The lowercased class.
     * @param array      $rows  The rows, keyed by the model's names.
     * @param array|null $only  The v2 names to answer, or null for all.
     * @param array|null $room  The bytes left for the identities of a list of
     *                          agent enrollments, full and cut. A list in
     *                          blocks gives each block the same variable.
     *
     * @return array
     */
    public static function shape($class, array $rows, $only = null, &$room = null)
    {
        switch ($class) {
            case 'image':
                // The facts can be large, so read them only when they are
                // wanted, with one query for the whole page.
                if (null !== $only && !in_array('captureFacts', $only, true)) {
                    break;
                }
                $facts = RouteRead::_captureFacts(array_column($rows, 'engine', 'id'));
                foreach ($rows as &$row) {
                    $row['captureFacts'] = $facts[(int)$row['id']];
                }
                break;
            case 'plugin':
                foreach ($rows as &$row) {
                    $row['icon'] = Plugin::declaredIcon($row['icon']);
                }
                break;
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
            case 'hardwaremodelrule':
                foreach ($rows as &$row) {
                    $row['conditions'] = HardwareModelRule::otherConditions($row['conditions']);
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
            case 'agentenrolltoken':
                foreach ($rows as &$row) {
                    $row['state'] = Token::state($row['uses'], $row['expires']);
                    $row['uses'] = Token::UNLIMITED === (int)$row['uses'] ? null : $row['uses'];
                }
                break;
            case 'agentenrollment':
                // The size limits and the one query of the v1 list (#4519).
                $conflicts = [];
                $room = $room ?? [RouteAgent::ENROLLMENT_LIST, RouteAgent::ENROLLMENT_LIST];
                foreach ($rows as $i => $one) {
                    $text = (string)$one['identity'];
                    $identity = json_decode($text, true);
                    $identity = is_array($identity) ? $identity : [];
                    $conflicts[$i] = RouteAgent::_conflictMacs((string)$one['reason'], $identity);
                    $denied = 'denied' === ($one['state'] ?? '');
                    $rows[$i]['identity'] = (object)RouteAgent::_listedIdentity($text, $identity, $room[0], $room[1], $denied);
                    if ($denied) {
                        $rows[$i]['decisionVersion'] = \FOG\Agent\Enrollment::decisionVersion((int)$one['id'], (string)$one['decisionVersion']);
                    } else {
                        $rows[$i]['state'] = 'pending';
                        $rows[$i]['decided'] = null;
                        $rows[$i]['decisionVersion'] = null;
                    }
                }
                $named = RouteAgent::_enrollmentConflictHosts($conflicts);
                $ids = [];
                foreach ($named as $hosts) {
                    $ids += $hosts;
                }
                $seen = array_flip(V2Scope::visibleIds('host', array_keys($ids)));
                foreach ($rows as $i => $one) {
                    // hostId is the bound host.
                    $rows[$i]['conflictHosts'] = array_values(
                        array_diff_key(
                            array_intersect_key($named[$i] ?? [], $seen),
                            [(int)$one['hostID'] => 0]
                        )
                    );
                }
                break;
            case 'imageverification':
                $current = self::_generations(array_column($rows, 'imageID'));
                $cutoff = ImageIntegrity::validCutoff();
                foreach ($rows as &$row) {
                    // Under another state the list is of an earlier check
                    // (ImageVerificationManager::sourceFailed()).
                    $failures = ImageIntegrity::FAILED === $row['state'] ? $row['failures'] : null;
                    $state = ImageIntegrity::derive(
                        $row['state'],
                        (int)$row['generation'],
                        $current[(int)$row['imageID']] ?? 0,
                        $row['readAt'],
                        $cutoff
                    );
                    $row['state'] = ImageIntegrity::apiRows([['state' => $state]])[0]['state'];
                    list($count, $items) = ImageIntegrity::decodeFailures($failures);
                    $row['failures'] = ['count' => $count, 'items' => $items];
                }
                break;
        }

        return $rows;
    }
    /**
     * The objects of a list of agent enrollments, up to 100 at a time, with
     * the identities that the list did not read (UNREAD, #4560).
     *
     * @param array      $rows The rows of the list, which are the ones that
     *                         the caller may see.
     * @param array|null $only The v2 names to answer, or null for all.
     *
     * @throws \PDOException When the identities cannot be read.
     *
     * @return \Generator
     */
    public static function enrollments(array $rows, $only)
    {
        $room = null;
        foreach (array_chunk($rows, 100) as $some) {
            $read = self::$DB->link()->prepare(
                sprintf(
                    'SELECT `aeID`, `aeIdentity` FROM `agentEnrollment` WHERE `aeID` IN (%s)',
                    implode(', ', array_map('intval', array_column($some, 'id')))
                )
            );
            $read->execute();
            $texts = $read->fetchAll(\PDO::FETCH_KEY_PAIR);
            foreach ($some as $i => $row) {
                $some[$i]['identity'] = $texts[(int)$row['id']] ?? '';
            }
            unset($texts);
            yield V2Entity::rows('agentenrollment', $some, $only, [], $room);
        }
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
        // The image was checked, so what is missing is the generation.
        return self::_asField('generation', HTTPResponseCodes::HTTP_NOT_FOUND, static function () use ($body) {
            return (int)RouteImages::imageRestore($body->sourceImageID, $body->generation)['restoreID'];
        });
    }
    /**
     * Makes an object whose answer holds a secret. No later answer has it.
     *
     * @param string $class The lowercased class.
     * @param object $given The decoded body.
     *
     * @return array [status, body, header lines]
     */
    public static function issue($class, $given)
    {
        $headers = [];
        switch ($class) {
            case 'webhookendpoint':
                // A client of v2 reads the v2 names, so its webhook gets them.
                $body = (array)V2Entity::body($class, $given) + [Endpoints::VERSION_FIELD => EventBody::VERSION];
                list($endpoint, $secret) = self::_webhook(static function () use ($body) {
                    return Endpoints::create($body, true);
                });
                $id = (int)$endpoint->get('id');
                $headers[] = 'Location: ' . V2Router::base() . V2Routes::pathOf($class) . '/' . $id;
                break;
            case 'agentenrolltoken':
                list($id, $secret) = self::_mintToken(V2Entity::body($class, $given));
                break;
            case 'bootpin':
                list($id, $secret) = self::_issuePin($given);
                break;
            default:
                throw new \LogicException('v2 issues no ' . $class);
        }

        return [HTTPResponseCodes::HTTP_CREATED, self::_withSecret($class, $id, $secret), $headers];
    }
    /**
     * An object and the secret that this one answer shows.
     *
     * @param string $class  The lowercased class.
     * @param int    $id     The id.
     * @param string $secret The secret.
     *
     * @return array
     */
    private static function _withSecret($class, $id, $secret)
    {
        return V2Entity::answer($class, $id) + [self::SECRETS[$class] => (string)$secret];
    }
    /**
     * Mints an enrollment token through the v1 service.
     *
     * @param object $body What V2Entity::body() answered.
     *
     * @return array [id, token]
     */
    private static function _mintToken($body)
    {
        // null is unlimited here, and body() answers '' for it. The -1 of v1
        // is a number a client can send by mistake.
        if ('' === ($body->uses ?? 1)) {
            $body->uses = Token::UNLIMITED;
        } elseif (($body->uses ?? 1) < 1) {
            throw V2Entity::refuse([
                V2Entity::fieldError('uses', 'validation.invalid', _('This field takes a whole number of at least 1, or null for no limit.'))
            ]);
        }
        RouteRequest::useBody($body);
        try {
            $minted = RouteAgent::agentTokenMint();
        } catch (RouteProblem $e) {
            // The text of a 400 starts with the v1 name of the field.
            $text = $e->text();
            $key = (string)strtok($text, ' ');
            if (HTTPResponseCodes::HTTP_BAD_REQUEST !== $e->getCode() || !isset(self::SHOWN['agentenrolltoken'][$key])) {
                throw $e;
            }
            $name = V2Name::field($key);
            throw V2Entity::refuse([
                V2Entity::fieldError($name, 'validation.invalid', $name . substr($text, strlen($key)))
            ]);
        }

        return [$minted['id'], $minted['token']];
    }
    /**
     * Issues a boot PIN through the v1 service of its target.
     *
     * @param object $given The decoded body.
     *
     * @return array [id, PIN]
     */
    private static function _issuePin($given)
    {
        $errors = self::_closedBody($given, self::PIN_FIELDS);
        $targets = array_values(array_intersect(self::PIN_TARGETS, array_keys(get_object_vars($given))));
        if (!count($targets)) {
            $errors[] = V2Entity::fieldError('imageId', 'validation.required', _('Send one of these fields: imageId, multicastSessionId.'));
        } elseif (count($targets) > 1) {
            $errors[] = V2Entity::fieldError('multicastSessionId', 'validation.invalid', _('Send only one of these fields: imageId, multicastSessionId.'));
        }
        if (property_exists($given, 'unattended') && ['multicastSessionId'] === $targets) {
            $errors[] = V2Entity::fieldError('unattended', 'validation.invalid', _('This field is for a PIN of an image only.'));
        }
        if (is_int($given->minutes ?? null)) {
            try {
                BootPin::lifetimeMinutes($given->minutes);
            } catch (\Exception $e) {
                $errors[] = V2Entity::fieldError('minutes', 'validation.invalid', $e->getMessage());
            }
        }
        if (count($errors)) {
            throw V2Entity::refuse($errors);
        }
        $name = $targets[0];
        RouteRequest::useBody($given);
        try {
            $issued = 'imageId' === $name
                ? RouteImages::imagePin($given->imageId)
                : RouteImages::multicastSessionPin($given->multicastSessionId);
        } catch (RouteProblem $e) {
            // The id is in the body here, so its miss is about a field. One the
            // caller may not see reads as one that is not there.
            if (self::_isMiss($e)) {
                throw V2Entity::refuse([V2Entity::noReference($name, $given->{$name})]);
            }
            if (HTTPResponseCodes::HTTP_BAD_REQUEST === $e->getCode()) {
                throw V2Entity::refuse([V2Entity::fieldError($name, 'validation.invalid', $e->text())]);
            }
            throw $e;
        }

        return [$issued['id'], $issued['pin']];
    }
    /**
     * Checks a body that no table of fields describes.
     *
     * @param object $given The decoded body.
     * @param array  $types Name => JSON type.
     *
     * @return array The errors[] entries.
     */
    private static function _closedBody($given, array $types)
    {
        $errors = [];
        foreach (get_object_vars($given) as $name => $value) {
            $errors[] = V2Entity::typeError($name, $value, (array)($types[$name] ?? []));
        }

        return array_values(array_filter($errors));
    }
    /**
     * Whether a v1 service refused because the object is not there, or is one
     * the caller may not see.
     *
     * @param RouteProblem $e The refusal.
     *
     * @return bool
     */
    private static function _isMiss(RouteProblem $e)
    {
        return HTTPResponseCodes::HTTP_NOT_FOUND === $e->getCode()
            || 'auth.out_of_scope' === (json_decode((string)$e->body(), true)['code'] ?? '');
    }
    /**
     * Approves or denies one agent enrollment.
     *
     * The v1 service checks the host of the row, so it is asked first and a
     * row the caller may not see is not read here.
     *
     * @param int         $id    The id.
     * @param string      $op    `approve` or `deny`.
     * @param object|null $given The decoded body of an approval, or null for
     *                           none. V2Handler refuses the body of a denial.
     *
     * @return array [status, body, header lines]
     */
    public static function decide($id, $op, $given = null)
    {
        if ('allow-again' === $op) {
            $errors = self::_closedBody($given ?? new \stdClass(), ['decisionVersion' => ['string']]);
            if (!$errors && !\FOG\Agent\Enrollment::validDecisionVersion($given->decisionVersion ?? null)) {
                $errors[] = V2Entity::fieldError('decisionVersion', 'validation.invalid', _('Provide the version of the denied enrollment.'));
            }
            if ($errors) {
                throw V2Entity::refuse($errors);
            }
            RouteRequest::useBody((object)['decisionVersion' => $given->decisionVersion]);
        } elseif (null !== $given) {
            $errors = self::_closedBody($given, ['hostId' => ['integer']]);
            if (count($errors)) {
                throw V2Entity::refuse($errors);
            }
            RouteRequest::useBody((object)(isset($given->hostId) ? ['hostID' => $given->hostId] : []));
        }
        try {
            $row = RouteAgent::agentEnrollmentDecide($id, $op);
        } catch (RouteProblem $e) {
            if (self::_isMiss($e)) {
                throw new RouteProblem(HTTPResponseCodes::HTTP_NOT_FOUND, Problem::notFound('agentenrollment'));
            }
            throw $e;
        }

        return [
            HTTPResponseCodes::HTTP_SUCCESS,
            ['id' => $row['id'], 'hostId' => $row['hostID'] ?: null, 'state' => $row['state']],
            []
        ];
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
                Endpoints::update($entity->get('id'), (array)$body, true);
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
        // protected is a boolean here, so a 400 is about the label.
        self::_asField('label', HTTPResponseCodes::HTTP_BAD_REQUEST, static function () use ($entity) {
            RouteImages::imageGenerationUpdate($entity->get('imageID'), $entity->get('generation'));
        });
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
        if ('bootpin' === $class || 'agentenrolltoken' === $class) {
            $id = (int)$entity->get('id');
            'bootpin' === $class ? RouteImages::bootPinRevoke($id) : RouteAgent::agentTokenRevoke($id);

            return [HTTPResponseCodes::HTTP_NO_CONTENT, null, []];
        }
        if ('imagearchive' !== $class) {
            throw new \LogicException('v2 deletes no ' . $class);
        }
        RouteImages::imageGenerationDelete($entity->get('imageID'), $entity->get('generation'));

        // Not read again: the image service can have removed the row already.
        // It has no tag then.
        $tags = V2Entity::tags($class, [(int)$entity->get('id')]);
        $entity->set('state', 'deleting');

        return [HTTPResponseCodes::HTTP_ACCEPTED, V2Entity::one($class, $entity, $tags), []];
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
            case 'getFirmwareMinimums':
                return [HTTPResponseCodes::HTTP_SUCCESS, ['minimums' => FirmwareCompliance::minimums($id)], []];
            case 'setFirmwareMinimum':
                $minimum = RouteRequest::_requestObject();
                $errors = self::_closedBody($minimum, ['guid' => 'string', 'version' => ['string', 'NULL'], 'versionFormat' => 'string']);
                foreach (['guid', 'version'] as $required) {
                    if (!property_exists($minimum, $required)) {
                        $errors[] = V2Entity::fieldError($required, 'validation.required', _('This field is required.'));
                    }
                }
                if ($errors) {
                    throw V2Entity::refuse($errors);
                }
                FirmwareCompliance::setMinimum($id, $minimum->guid, $minimum->version, $minimum->versionFormat ?? '');
                return [HTTPResponseCodes::HTTP_NO_CONTENT, null, []];
            case 'test':
                $delivery = self::_webhook(static function () use ($id) {
                    return Endpoints::testSend($id);
                });

                return self::_delivery($delivery);
            case 'rotateSecret':
                $secret = self::_webhook(static function () use ($id) {
                    return Endpoints::rotate($id);
                })[1];

                return [HTTPResponseCodes::HTTP_SUCCESS, self::_withSecret('webhookendpoint', $id, $secret), []];
            case 'removeAgentSeat':
                $given = RouteRequest::_requestObject();
                $errors = self::_closedBody($given, ['os' => 'string']);
                if (!property_exists($given, 'os')) {
                    $errors[] = V2Entity::fieldError('os', 'validation.required', _('This field is required.'));
                }
                if (count($errors)) {
                    throw V2Entity::refuse($errors);
                }
                RouteRequest::useBody($given);
                // The host was checked, so what is missing is the seat.
                self::_asField('os', HTTPResponseCodes::HTTP_NOT_FOUND, static function () use ($id) {
                    RouteAgent::agentSeatRemove($id);
                });

                return [HTTPResponseCodes::HTTP_NO_CONTENT, null, []];
            case 'redeliver':
                self::_webhook(static function () use ($id) {
                    Endpoints::redeliver($id);
                });

                return self::_delivery($id);
            case 'verify':
                // No files to verify (#3690).
                $reason = ImagingEngine::dataRefusal($entity, false);
                if ('' !== $reason) {
                    throw RouteProblem::coded(HTTPResponseCodes::HTTP_CONFLICT, 'request.conflict', $reason);
                }
                ImageIntegrity::request($id);
                Audit::record(ImageIntegrity::requestAuditRow($id, $entity->get('name')));

                return [HTTPResponseCodes::HTTP_ACCEPTED, null, []];
            case 'readWim':
                $body = self::_asConflict(HTTPResponseCodes::HTTP_CONFLICT, static function () use ($id) {
                    return RouteImages::imageWim($id);
                });
                $body['editions'] = array_map(static function ($edition) {
                    return [
                        'index' => $edition['index'],
                        'name' => $edition['name'],
                        'edition' => $edition['edition'],
                        'architecture' => $edition['arch'],
                        'appliedBytes' => $edition['appliedBytes'],
                        'refusal' => $edition['refusal'],
                    ];
                }, $body['editions']);

                return [HTTPResponseCodes::HTTP_SUCCESS, $body, []];
            case 'importWim':
                $given = RouteRequest::_requestObject();
                $errors = self::_closedBody($given, ['index' => 'integer', 'fileId' => 'string']);
                if (!property_exists($given, 'index')) {
                    $errors[] = V2Entity::fieldError('index', 'validation.required', _('This field is required.'));
                }
                if (count($errors)) {
                    throw V2Entity::refuse($errors);
                }
                RouteRequest::useBody($given);
                // A 400 is about the index: below 1, or not in the file.
                $body = self::_asField('index', HTTPResponseCodes::HTTP_BAD_REQUEST, static function () use ($id) {
                    return self::_asConflict(HTTPResponseCodes::HTTP_CONFLICT, static function () use ($id) {
                        return RouteImages::imageWimImport($id);
                    });
                });

                return [HTTPResponseCodes::HTTP_ACCEPTED, $body, []];
            case 'createWimEdition':
                $given = RouteRequest::_requestObject();
                $errors = self::_closedBody($given, ['name' => 'string', 'index' => 'integer']);
                foreach (['name', 'index'] as $field) {
                    if (!property_exists($given, $field)) {
                        $errors[] = V2Entity::fieldError($field, 'validation.required', _('This field is required.'));
                    }
                }
                $refusal = is_string($given->name ?? null) ? WimEdition::nameRefusal($given->name) : '';
                if ('' !== $refusal) {
                    $errors[] = V2Entity::fieldError('name', 'validation.invalid', $refusal);
                }
                if (count($errors)) {
                    throw V2Entity::refuse($errors);
                }
                RouteRequest::useBody($given);
                // The name is checked, so a 400 is about the index.
                $body = self::_asField('index', HTTPResponseCodes::HTTP_BAD_REQUEST, static function () use ($id) {
                    return self::_asConflict(HTTPResponseCodes::HTTP_CONFLICT, static function () use ($id) {
                        return RouteImages::imageWimEdition($id);
                    });
                });

                return [HTTPResponseCodes::HTTP_CREATED, $body, []];
            case 'previewEngine':
                $body = self::_asConflict(HTTPResponseCodes::HTTP_CONFLICT, static function () use ($id) {
                    return RouteImages::imageEngine($id);
                });

                return [HTTPResponseCodes::HTTP_SUCCESS, self::_engineJob($body), []];
            case 'changeEngine':
                $given = RouteRequest::_requestObject();
                $errors = self::_closedBody($given, ['engine' => 'string', 'token' => 'string', 'deleteData' => 'boolean']);
                foreach (['engine', 'token'] as $field) {
                    if (!property_exists($given, $field)) {
                        $errors[] = V2Entity::fieldError($field, 'validation.required', _('This field is required.'));
                    }
                }
                if ('' === ($given->token ?? null)) {
                    $errors[] = V2Entity::fieldError('token', 'validation.invalid', _('token must be the text that the preview gave.'));
                }
                if (count($errors)) {
                    throw V2Entity::refuse($errors);
                }
                RouteRequest::useBody($given);
                // The token is checked, so a 400 is about the engine.
                $body = self::_asField('engine', HTTPResponseCodes::HTTP_BAD_REQUEST, static function () use ($id) {
                    return self::_asConflict(HTTPResponseCodes::HTTP_CONFLICT, static function () use ($id) {
                        return RouteImages::imageEngineChange($id);
                    });
                });

                // A job: the change is not done yet.
                return [
                    isset($body['job']) ? HTTPResponseCodes::HTTP_ACCEPTED : HTTPResponseCodes::HTTP_SUCCESS,
                    self::_engineJob($body),
                    []
                ];
            case 'retryEngineChange':
                $body = self::_asConflict(HTTPResponseCodes::HTTP_CONFLICT, static function () use ($id) {
                    return RouteImages::imageEngineRetry($id);
                });

                return [HTTPResponseCodes::HTTP_ACCEPTED, self::_engineJob($body), []];
            case 'cancelEngineChange':
                $body = self::_asConflict(HTTPResponseCodes::HTTP_CONFLICT, static function () use ($id) {
                    return RouteImages::imageEngineCancel($id);
                });

                return [HTTPResponseCodes::HTTP_SUCCESS, $body, []];
            case 'getPools':
                $body = self::_asConflict(HTTPResponseCodes::HTTP_CONFLICT, static function () use ($id) {
                    return RouteImages::imagePools($id);
                });

                return [HTTPResponseCodes::HTTP_SUCCESS, self::_poolJob($body), []];
            case 'moveToPool':
                $given = RouteRequest::_requestObject();
                $errors = self::_closedBody($given, ['nodeId' => 'integer', 'poolId' => 'integer', 'kind' => 'string', 'sourcePoolId' => 'integer']);
                $kind = $given->kind ?? 'current';
                $archives = 'archives' === $kind;
                if (!in_array($kind, ['current', 'archives'], true)) {
                    $errors[] = V2Entity::fieldError('kind', 'validation.invalid', _('Choose Current or archived generations.'));
                }
                if ($archives && !property_exists($given, 'sourcePoolId')) {
                    $errors[] = V2Entity::fieldError('sourcePoolId', 'validation.required', _('This field is required.'));
                } elseif (property_exists($given, 'sourcePoolId') && (!$archives || $given->sourcePoolId < 0)) {
                    $errors[] = V2Entity::fieldError('sourcePoolId', 'validation.invalid', _('Choose an archive source pool.'));
                }
                foreach (['nodeId', 'poolId'] as $field) {
                    if (!property_exists($given, $field)) {
                        $errors[] = V2Entity::fieldError($field, 'validation.required', _('This field is required.'));
                    } elseif (is_int($given->{$field}) && $given->{$field} < 1
                        && !($archives && 'poolId' === $field && 0 === $given->{$field})
                    ) {
                        $errors[] = V2Entity::fieldError($field, 'validation.invalid', _('This must be a whole number above 0.'));
                    }
                }
                if (count($errors)) {
                    throw V2Entity::refuse($errors);
                }
                RouteRequest::useBody((object)['nodeID' => $given->nodeId, 'poolID' => $given->poolId,
                    'kind' => $kind, 'sourcePoolID' => $given->sourcePoolId ?? null]);
                // The image is there, so a 404 is about the storage node.
                $body = self::_asField('nodeId', HTTPResponseCodes::HTTP_NOT_FOUND, static function () use ($id) {
                    return self::_asConflict(HTTPResponseCodes::HTTP_CONFLICT, static function () use ($id) {
                        return RouteImages::imagePoolMove($id);
                    });
                });

                return [HTTPResponseCodes::HTTP_ACCEPTED, self::_poolJob($body), []];
            case 'retryPoolMove':
                $body = self::_asConflict(HTTPResponseCodes::HTTP_CONFLICT, static function () use ($id) {
                    return RouteImages::imagePoolRetry($id);
                });

                return [HTTPResponseCodes::HTTP_ACCEPTED, self::_poolJob($body), []];
            case 'cancelPoolMove':
                $body = self::_asConflict(HTTPResponseCodes::HTTP_CONFLICT, static function () use ($id) {
                    return RouteImages::imagePoolCancel($id);
                });

                return [HTTPResponseCodes::HTTP_SUCCESS, $body, []];
            case 'install':
                // The request is right: the state of the plugin refuses it.
                self::_asConflict(HTTPResponseCodes::HTTP_BAD_REQUEST, static function () use ($id) {
                    RouteSystem::pluginInstall($id);
                });

                return [
                    HTTPResponseCodes::HTTP_SUCCESS,
                    V2Entity::answer('plugin', $id),
                    []
                ];
            case 'uploadSnapinFiles':
                $files = $_FILES[self::UPLOAD_FIELD] ?? [];
                // One file with no [] in its name. The service reads a list.
                if (is_string($files['name'] ?? null)) {
                    $files = array_map(static function ($value) {
                        return [$value];
                    }, $files);
                }
                if (!is_array($files['name'] ?? null) || '' === implode('', $files['name'])) {
                    throw V2Entity::refuse([
                        V2Entity::fieldError(self::UPLOAD_FIELD, 'validation.required', _('Send one or more files in this multipart field.'))
                    ]);
                }
                if (UploadLimit::filesDropped()) {
                    throw V2Entity::refuse([
                        V2Entity::fieldError(self::UPLOAD_FIELD, 'validation.invalid', UploadLimit::tooManyMessage())
                    ]);
                }
                $_FILES[self::UPLOAD_SOURCE] = $files;
                self::_asField(self::UPLOAD_FIELD, HTTPResponseCodes::HTTP_BAD_REQUEST, static function () use ($id) {
                    RouteEntityWrite::uploadSnapinFiles($id);
                });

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
            $value = null === $source ? FOG_VERSION : (string)$facts[$source];
            $out[$name] = '' === $value ? null : $value;
        }

        return $out;
    }
    /**
     * A 202 with the delivery the server sends later.
     *
     * @param int $id The id.
     *
     * @return array [status, body, header lines]
     */
    private static function _delivery($id)
    {
        return [
            HTTPResponseCodes::HTTP_ACCEPTED,
            V2Entity::answer('webhookdelivery', $id),
            []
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
     * The answer of an engine action, with its job in the form of v2: a time
     * in UTC, and null for a value that is not there (ADR 0050).
     *
     * @param array $body The answer of the v1 service.
     *
     * @return array
     */
    private static function _engineJob(array $body): array
    {
        if (isset($body['job'])) {
            $body['job'] = RouteImages::jobOut($body['job']);
        }

        return $body;
    }
    /**
     * The answer of a pool route, with the names of v2 in its job.
     *
     * @param array $body The answer of the v1 service.
     *
     * @return array
     */
    private static function _poolJob(array $body): array
    {
        if (isset($body['job'])) {
            $body['job'] = ['nodeId' => $body['job']['nodeID']] + $body['job'];
            unset($body['job']['nodeID']);
        }
        if (isset($body['archives'])) {
            $body['archives'] = array_map(static function (array $choice): array {
                $choice['nodeId'] = $choice['nodeID'];
                unset($choice['nodeID']);
                return $choice;
            }, $body['archives']);
        }

        return $body;
    }
    /**
     * Calls a v1 service whose refusal with one status is about the stored
     * state, and makes that refusal the v2 conflict.
     *
     * @param int      $status The status.
     * @param callable $work   The call.
     *
     * @return mixed What the call returned.
     */
    private static function _asConflict($status, callable $work)
    {
        try {
            return $work();
        } catch (RouteProblem $e) {
            if ($status !== $e->getCode()) {
                throw $e;
            }
            throw RouteProblem::coded(HTTPResponseCodes::HTTP_CONFLICT, 'request.conflict', $e->text());
        }
    }
    /**
     * Calls a v1 service whose refusal with one status is about one field, and
     * makes that refusal a 422 that names the field.
     *
     * @param string   $name   The v2 field.
     * @param int      $status The status.
     * @param callable $work   The call.
     *
     * @return mixed What the call returned.
     */
    private static function _asField($name, $status, callable $work)
    {
        try {
            return $work();
        } catch (RouteProblem $e) {
            if ($status !== $e->getCode()) {
                throw $e;
            }
            throw V2Entity::refuse([V2Entity::fieldError($name, 'validation.invalid', $e->text())]);
        }
    }
}
