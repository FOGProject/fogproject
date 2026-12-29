<?php
/**
 * The webhook endpoint service: what the REST routes and the page both do.
 *
 * PHP version 7.4+
 *
 * @category Endpoints
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Webhook;

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Exception\WebhookProblem;
use FOG\Items\WebhookEndpoint;
use FOG\Router\ETag;
use FOG\Router\RouteFieldPolicy;

/**
 * The webhook endpoint service: what the REST routes and the page both do.
 *
 * ADR 0051 section 6. The REST routes (Route::webhook*()) and the Webhooks
 * page (FOGConfigurationPage::webhook*Post()) call the same methods, so a
 * rule is written once. Each caller turns a WebhookProblem into its own
 * answer.
 *
 * VISIBILITY. A caller sees and acts on only the endpoints it owns. A holder
 * of '*' (Authorization::isUnrestricted()) sees all. The check is in find()
 * and in the list query, and a caller with no user id sees nothing. A
 * refusal for another owner's endpoint is the same "not found" a missing id
 * gets, so an id does not reveal whether it exists.
 *
 * THE SECRET. create() and rotate() return the plaintext secret to their
 * caller once. Only its hash and its ciphertext are stored. No other method
 * returns it, and present() has no key for it.
 *
 * @category Endpoints
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Endpoints extends FOGBase
{
    /**
     * The wire names an endpoint may ask for (ADR 0051 section 6).
     *
     * @var array
     */
    const WIRE_NAMES = [
        Outbox::TASK_COMPLETED,
        Outbox::TASK_FAILED,
        Outbox::TASK_CANCELED,
        EntityEvents::HOST_CREATED,
        EntityEvents::HOST_UPDATED,
        EntityEvents::HOST_DELETED,
        EntityEvents::IMAGE_CREATED,
        EntityEvents::IMAGE_UPDATED,
        EntityEvents::IMAGE_DELETED,
        EntityEvents::SNAPIN_CREATED,
        EntityEvents::SNAPIN_UPDATED,
        EntityEvents::SNAPIN_DELETED
    ];

    /**
     * The one prefix entry an endpoint may ask for.
     *
     * @var string
     */
    const WIRE_PREFIX = 'task.*';

    /**
     * The wire name of a test send. Not a task event: no task has it.
     *
     * @var string
     */
    const TEST_WIRE = 'webhook.test';

    /**
     * How long the old secret keeps working after a rotation, in hours.
     *
     * @var int
     */
    const OVERLAP_HOURS = 24;

    /**
     * The longest URL, as the column holds it.
     *
     * @var int
     */
    const MAX_URL = 2048;

    /**
     * The longest name, as the column holds it.
     *
     * @var int
     */
    const MAX_NAME = 255;

    /**
     * The most events in a request. A repeated one counts.
     *
     * @var int
     */
    const MAX_EVENTS = 100;

    /**
     * The page size of a list that asks for none, and the largest page.
     *
     * @var int
     */
    const DEFAULT_PAGE = 100;
    const MAX_PAGE = 500;

    /**
     * The fields a client may send, by request.
     *
     * @var array
     */
    const CREATE_FIELDS = ['url', 'name', 'events', 'enabled'];
    const EDIT_FIELDS = ['url', 'name', 'events', 'enabled', 'paused'];

    /**
     * The field that names the version of the delivery body (ADR 0051). Only
     * /api/v2 and the page know it: each method that can take or show it has
     * a $versioned argument, and is false for the v1 routes.
     *
     * @var string
     */
    const VERSION_FIELD = 'apiVersion';

    /**
     * The acting user's id, or 0 when there is none.
     *
     * @return int
     */
    public static function callerID()
    {
        return self::$FOGUser->isValid()
            ? (int)self::$FOGUser->get('id')
            : 0;
    }

    /**
     * Whether the caller sees every endpoint.
     *
     * @return bool
     */
    public static function seesAll()
    {
        return Authorization::isUnrestricted();
    }

    /**
     * Text made valid UTF-8, so the JSON encoder cannot fail on it.
     *
     * @param string $text The text.
     *
     * @return string
     */
    private static function _utf8($text)
    {
        return (string)iconv('UTF-8', 'UTF-8//IGNORE', $text);
    }

    /**
     * As _utf8(), and null stays null.
     *
     * @param mixed $text The text or null.
     *
     * @return string|null
     */
    private static function _utf8OrNull($text)
    {
        return null === $text ? null : self::_utf8((string)$text);
    }

    /**
     * Whether the caller may read the response snippet and the error text of
     * an attempt.
     *
     * The snippet is the first 1 KiB of what the endpoint answered. It can
     * hold what an internal service said, and the error text can hold a guard
     * reason that names an internal address, so both need the edit
     * permission.
     *
     * @return bool
     */
    public static function maySeeSnippet()
    {
        return Authorization::can('webhook.edit');
    }

    /**
     * A WebhookProblem for an endpoint or delivery the caller cannot see.
     *
     * @return WebhookProblem
     */
    public static function notFound()
    {
        return new WebhookProblem(_('No such webhook.'), 404, 'webhook.not_found');
    }

    /**
     * The WHERE of a visible-endpoint query.
     *
     * @param array  $bind  The bindings, to which the owner is added.
     * @param string $alias The table alias, with its dot, or ''.
     *
     * @return string
     */
    private static function _visible(array &$bind, $alias = '')
    {
        if (self::seesAll()) {
            return '1 = 1';
        }
        if (self::callerID() < 1) {
            return '1 = 0';
        }
        $bind[':owner'] = self::callerID();
        return $alias . '`wepOwnerID` = :owner'
            . self::_scoped('webhookendpoint', $alias . '`wepID`');
    }

    /**
     * The boundary a plugin sets on a list, as one more condition.
     *
     * @param string $class  The class of the rows.
     * @param string $column The id column, quoted.
     *
     * @return string '' when no boundary applies.
     */
    private static function _scoped($class, $column)
    {
        $where = Authorization::scopedObjectWhere($class, $column);

        return null === $where ? '' : ' AND (' . $where . ')';
    }

    /**
     * The start and length of a page from a request.
     *
     * @param mixed $start  The requested offset.
     * @param mixed $length The requested size.
     *
     * @return array [start, length]
     */
    public static function page($start, $length)
    {
        $length = (int)$length;
        if ($length < 1) {
            $length = self::DEFAULT_PAGE;
        }
        return [max(0, (int)$start), min($length, self::MAX_PAGE)];
    }

    /**
     * One page of the visible endpoints, as the response rows.
     *
     * @param int  $start     The first row.
     * @param int  $length    The page size.
     * @param bool $versioned Whether to show the version field.
     *
     * @return array [rows, total]
     */
    public static function rows($start, $length, $versioned = false)
    {
        $bind = [];
        $where = self::_visible($bind);
        $total = self::$DB->query(
            'SELECT COUNT(*) AS `n` FROM `webhookEndpoints` WHERE ' . $where,
            [],
            $bind
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $found = self::$DB->query(
            'SELECT `wepID` AS `id`, `wepOwnerID` AS `ownerID`, '
            . '`wepName` AS `name`, `wepURL` AS `url`, '
            . '`wepEvents` AS `events`, `wepEnabled` AS `enabled`, '
            . '`wepPaused` AS `paused`, `wepDeadCount` AS `deadCount`, '
            . '`wepPrevSecretEnc` AS `prevSecretEnc`, '
            . '`wepPrevSecretExpires` AS `prevSecretExpires`, '
            . '`wepCreatedTime` AS `createdTime`, '
            . '`wepCreatedBy` AS `createdBy`, '
            . '`wepApiVersion` AS `apiVersion` '
            . 'FROM `webhookEndpoints` WHERE ' . $where
            . ' ORDER BY `wepID` ASC LIMIT ' . (int)$start . ', ' . (int)$length,
            [],
            $bind
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $rows = [];
        foreach ((is_array($found) ? $found : []) as $row) {
            $rows[] = self::_shape($row, $versioned);
        }
        return [$rows, (int)($total[0]['n'] ?? 0)];
    }

    /**
     * The endpoint with this id, when the caller may see it.
     *
     * @param int $id The endpoint id.
     *
     * @return WebhookEndpoint|null Null for a missing id, for another owner's
     *                              endpoint, and for one a plugin hides.
     */
    public static function find($id)
    {
        $id = (int)$id;
        if ($id < 1 || (!self::seesAll() && self::callerID() < 1)) {
            return null;
        }
        $endpoint = new WebhookEndpoint($id);
        if (!$endpoint->isValid()) {
            return null;
        }
        if (!self::seesAll()
            && (int)$endpoint->get('ownerID') !== self::callerID()
        ) {
            return null;
        }
        // The routes name no class, so the router does not ask this.
        if (!Authorization::objectInScope('webhookendpoint', $id)) {
            return null;
        }
        return $endpoint;
    }

    /**
     * The endpoint with this id, or the not-found refusal.
     *
     * @param int $id The endpoint id.
     *
     * @throws WebhookProblem 404 when the caller cannot see it.
     *
     * @return WebhookEndpoint
     */
    public static function findOrFail($id)
    {
        $endpoint = self::find($id);
        if (null === $endpoint) {
            throw self::notFound();
        }
        return $endpoint;
    }

    /**
     * The response row of one endpoint.
     *
     * @param WebhookEndpoint $endpoint  The endpoint.
     * @param bool            $versioned Whether to show the version field.
     *
     * @return array
     */
    public static function present(WebhookEndpoint $endpoint, $versioned = false)
    {
        return self::_shape(
            [
                'id' => $endpoint->get('id'),
                'ownerID' => $endpoint->get('ownerID'),
                'name' => $endpoint->get('name'),
                'url' => $endpoint->get('url'),
                'events' => $endpoint->get('events'),
                'enabled' => $endpoint->get('enabled'),
                'paused' => $endpoint->get('paused'),
                'deadCount' => $endpoint->get('deadCount'),
                'prevSecretEnc' => $endpoint->get('prevSecretEnc'),
                'prevSecretExpires' => $endpoint->get('prevSecretExpires'),
                'createdTime' => $endpoint->get('createdTime'),
                'createdBy' => $endpoint->get('createdBy'),
                'apiVersion' => $endpoint->get('apiVersion')
            ],
            $versioned
        );
    }

    /**
     * Builds a response row from a stored one.
     *
     * The one place a row becomes a response, so a secret column has no way
     * out: the keys are written here, not copied. The previous secret is
     * read only to say whether an overlap is running, and its expiry is
     * shown only while it is in the future.
     *
     * @param array $row       The endpoint by friendly name.
     * @param bool  $versioned Whether to show the version field.
     *
     * @return array
     */
    private static function _shape(array $row, $versioned)
    {
        $events = json_decode((string)$row['events'], true);
        return [
            'id' => (int)$row['id'],
            'ownerID' => (int)$row['ownerID'],
            'name' => (string)$row['name'],
            'url' => (string)$row['url'],
            'events' => is_array($events) ? array_values($events) : [],
            'enabled' => (int)$row['enabled'],
            'paused' => (int)$row['paused'],
            'deadCount' => (int)$row['deadCount'],
            'prevSecretExpires' => self::overlapUntil($row['prevSecretEnc'], $row['prevSecretExpires']),
            'createdTime' => (string)$row['createdTime'],
            'createdBy' => (string)$row['createdBy']
        ] + ($versioned ? [self::VERSION_FIELD => (string)$row['apiVersion']] : []);
    }

    /**
     * When the previous secret stops working, or null when none works now.
     *
     * @param mixed $sealed  The stored previous secret.
     * @param mixed $expires Its stored end.
     *
     * @return string|null
     */
    public static function overlapUntil($sealed, $expires)
    {
        return '' !== (string)$sealed && (string)$expires > self::storageNow()
            ? (string)$expires
            : null;
    }

    /**
     * Reads a boolean from a request value.
     *
     * @param mixed  $value The value.
     * @param string $field The field name, for the refusal.
     *
     * @throws WebhookProblem 400 validation.invalid.
     *
     * @return int 0 or 1.
     */
    private static function _flag($value, $field)
    {
        if (true === $value || 1 === $value || '1' === $value) {
            return 1;
        }
        if (false === $value || 0 === $value || '0' === $value) {
            return 0;
        }
        throw new WebhookProblem(
            _('The value must be true or false.'),
            400,
            'validation.invalid',
            $field
        );
    }

    /**
     * Checks a request body and returns the fields to store.
     *
     * Refuses a field the request may not set, so a client cannot write the
     * secret, the owner, the dead count or a pause. An empty event list
     * means every event, and is stored as an empty list (Matcher reads it so).
     *
     * @param array $body      The request body.
     * @param bool  $creating  Whether this is a create.
     * @param bool  $versioned Whether the version field is allowed.
     *
     * @throws WebhookProblem 400 with a validation code.
     *
     * @return array The checked fields, by friendly name.
     */
    private static function _clean(array $body, $creating, $versioned)
    {
        $allowed = $creating ? self::CREATE_FIELDS : self::EDIT_FIELDS;
        if ($versioned) {
            $allowed[] = self::VERSION_FIELD;
        }
        foreach (array_keys($body) as $key) {
            if (!in_array((string)$key, $allowed, true)) {
                throw new WebhookProblem(
                    _('This field is not known or cannot be set.'),
                    400,
                    'validation.unknown_field',
                    (string)$key
                );
            }
        }
        $clean = [];
        if (array_key_exists('url', $body)) {
            $url = $body['url'];
            if (!is_string($url) || '' === trim($url)) {
                throw new WebhookProblem(
                    _('The URL must be a non-empty string.'),
                    400,
                    'validation.invalid',
                    'url'
                );
            }
            $url = trim($url);
            if (strlen($url) > self::MAX_URL) {
                throw new WebhookProblem(
                    _('The URL is too long.'),
                    400,
                    'validation.invalid',
                    'url'
                );
            }
            // The same check the sender makes before every attempt. A
            // refusal here is the early answer; DNS may still change later.
            $verdict = UrlGuard::check($url);
            if (!$verdict['ok']) {
                throw new WebhookProblem(
                    (string)$verdict['reason'],
                    400,
                    'validation.invalid',
                    'url'
                );
            }
            $clean['url'] = $url;
        } elseif ($creating) {
            throw new WebhookProblem(
                _('A required field is empty'),
                400,
                'validation.required',
                'url'
            );
        }
        if (array_key_exists('name', $body)) {
            if (!is_string($body['name'])
                || strlen(trim($body['name'])) > self::MAX_NAME
            ) {
                throw new WebhookProblem(
                    _('The name must be text of 255 characters or fewer.'),
                    400,
                    'validation.invalid',
                    'name'
                );
            }
            $clean['name'] = trim($body['name']);
        }
        if (array_key_exists('events', $body)) {
            $clean['events'] = self::_events($body['events']);
        }
        if (array_key_exists('enabled', $body)) {
            $clean['enabled'] = self::_flag($body['enabled'], 'enabled');
        }
        if (array_key_exists('paused', $body)) {
            // Only the sender pauses an endpoint. A client may resume one.
            if (0 !== self::_flag($body['paused'], 'paused')) {
                throw new WebhookProblem(
                    _('Only the sender can pause an endpoint.'),
                    400,
                    'validation.invalid',
                    'paused'
                );
            }
            $clean['paused'] = 0;
        }
        if (array_key_exists(self::VERSION_FIELD, $body)) {
            if (!in_array($body[self::VERSION_FIELD], WebhookEndpoint::API_VERSIONS, true)) {
                throw new WebhookProblem(
                    _('The data format must be v1 or v2.'),
                    400,
                    'validation.invalid',
                    self::VERSION_FIELD
                );
            }
            $clean[self::VERSION_FIELD] = $body[self::VERSION_FIELD];
        }
        return $clean;
    }

    /**
     * Checks an event list.
     *
     * @param mixed $events The request value.
     *
     * @throws WebhookProblem 400 validation.invalid.
     *
     * @return array The wire names and prefixes, each once, in order.
     */
    private static function _events($events)
    {
        $invalid = new WebhookProblem(
            _('The events must be a list of task.completed, task.failed, '
                . 'task.canceled, task.*, or a host, image or snapin event '
                . 'such as host.created, image.updated or snapin.deleted.'),
            400,
            'validation.invalid',
            'events'
        );
        if (!is_array($events)) {
            throw $invalid;
        }
        if (RouteFieldPolicy::isListTooLong($events, null, self::MAX_EVENTS)) {
            throw new WebhookProblem(
                RouteFieldPolicy::listTooLongMessage(false, self::MAX_EVENTS),
                400,
                'validation.invalid',
                'events'
            );
        }
        $kept = [];
        foreach ($events as $event) {
            if (!is_string($event)) {
                throw $invalid;
            }
            $event = trim($event);
            if (self::WIRE_PREFIX !== $event
                && !in_array($event, self::WIRE_NAMES, true)
            ) {
                throw $invalid;
            }
            $kept[$event] = true;
        }
        return array_keys($kept);
    }

    /**
     * A new signing secret: 32 random bytes as 64 hex characters.
     *
     * @return string
     */
    private static function _newSecret()
    {
        return bin2hex(random_bytes(32));
    }

    /**
     * Encrypts a secret for storage, or refuses with the key problem.
     *
     * @param string $secret The secret.
     *
     * @throws WebhookProblem 503 webhook.key_unavailable.
     *
     * @return string The ciphertext.
     */
    private static function _seal($secret)
    {
        try {
            return SecretBox::encrypt($secret);
        } catch (\RuntimeException $e) {
            throw new WebhookProblem(
                _('The webhook signing key is not available on this server.'),
                503,
                'webhook.key_unavailable'
            );
        }
    }

    /**
     * Creates an endpoint owned by the caller.
     *
     * @param array $body      The request body.
     * @param bool  $versioned Whether the version field is allowed. Without
     *                         it the endpoint is v1.
     *
     * @throws WebhookProblem On a bad field, a refused URL, a missing key.
     *
     * @return array [WebhookEndpoint, plaintext secret]. The secret goes to
     *               the caller once, and is stored nowhere.
     */
    public static function create(array $body, $versioned = false)
    {
        if (self::callerID() < 1) {
            throw new WebhookProblem(
                _('You do not have permission to perform this action.'),
                403,
                'auth.forbidden'
            );
        }
        $clean = self::_clean($body, true, $versioned);
        $secret = self::_newSecret();
        // Before any row exists, so a missing key saves nothing.
        $sealed = self::_seal($secret);
        $endpoint = new WebhookEndpoint();
        $endpoint
            ->set('ownerID', self::callerID())
            ->set('name', $clean['name'] ?? '')
            ->set('url', $clean['url'])
            ->set('events', json_encode($clean['events'] ?? []))
            ->set('enabled', $clean['enabled'] ?? 1)
            ->set('paused', 0)
            ->set('deadCount', 0)
            ->set('apiVersion', $clean['apiVersion'] ?? WebhookEndpoint::API_VERSIONS[0])
            ->set('secretHash', SecretBox::hash($secret))
            ->set('secretEnc', $sealed);
        self::_saveOrThrow($endpoint);
        return [new WebhookEndpoint((int)$endpoint->get('id')), $secret];
    }

    /**
     * Saves an endpoint, or refuses with a 500.
     *
     * @param WebhookEndpoint $endpoint The endpoint.
     *
     * @throws WebhookProblem 500 server.internal.
     *
     * @return void
     */
    private static function _saveOrThrow(WebhookEndpoint $endpoint)
    {
        if (!$endpoint->save()) {
            throw new WebhookProblem(
                _('The webhook could not be saved.'),
                500,
                'server.internal'
            );
        }
    }

    /**
     * Edits an endpoint.
     *
     * Resuming (paused false on a paused endpoint) also sets the dead count
     * back to 0, so the endpoint is not paused again by the next failure.
     *
     * @param int   $id        The endpoint id.
     * @param array $body      The request body.
     * @param bool  $versioned Whether the version field is allowed.
     *
     * @throws WebhookProblem 404, or a bad field or a refused URL.
     *
     * @return WebhookEndpoint The saved endpoint.
     */
    public static function update($id, array $body, $versioned = false)
    {
        $endpoint = self::findOrFail($id);
        $clean = self::_clean($body, false, $versioned);
        if (isset($clean['url'])) {
            $endpoint->set('url', $clean['url']);
        }
        if (isset($clean['name'])) {
            $endpoint->set('name', $clean['name']);
        }
        if (isset($clean['events'])) {
            $endpoint->set('events', json_encode($clean['events']));
        }
        if (isset($clean['enabled'])) {
            $endpoint->set('enabled', $clean['enabled']);
        }
        if (isset($clean['apiVersion'])) {
            $endpoint->set('apiVersion', $clean['apiVersion']);
        }
        if (array_key_exists('paused', $clean)
            && 1 === (int)$endpoint->get('paused')
        ) {
            $endpoint->set('paused', 0)->set('deadCount', 0);
        }
        self::_saveOrThrow($endpoint);
        return new WebhookEndpoint((int)$endpoint->get('id'));
    }

    /**
     * Rotates the secret. The old one keeps working for 24 hours.
     *
     * A second rotation inside the 24 hours replaces the kept secret with the
     * one that was current, so only two secrets are valid at any time.
     *
     * @param int $id The endpoint id.
     *
     * @throws WebhookProblem 404, or 503 when the key is missing.
     * @throws \FOG\Router\RouteProblem 503 when the lock stays busy.
     *
     * @return array [WebhookEndpoint, the new plaintext secret].
     */
    public static function rotate($id)
    {
        // Before the lock: a wait would show that a hidden webhook exists.
        self::findOrFail($id);
        // Two rotations at once would both keep the same old secret, and the
        // new secret of one of them would be stored nowhere.
        $lock = ETag::lock('webhookEndpoints', (int)$id);
        try {
            return self::_rotate($id);
        } finally {
            ETag::unlock($lock);
        }
    }

    /**
     * The rotation, under the lock of the endpoint.
     *
     * @param int $id The endpoint id.
     *
     * @throws WebhookProblem 404, or 503 when the key is missing.
     *
     * @return array [WebhookEndpoint, the new plaintext secret].
     */
    private static function _rotate($id)
    {
        $endpoint = self::findOrFail($id);
        $secret = self::_newSecret();
        $sealed = self::_seal($secret);
        $until = self::niceDate('now')
            ->modify('+' . self::OVERLAP_HOURS . ' hours')
            ->format('Y-m-d H:i:s');
        $endpoint
            ->set('prevSecretEnc', (string)$endpoint->get('secretEnc'))
            ->set('prevSecretExpires', $until)
            ->set('secretHash', SecretBox::hash($secret))
            ->set('secretEnc', $sealed);
        self::_saveOrThrow($endpoint);
        return [new WebhookEndpoint((int)$endpoint->get('id')), $secret];
    }

    /**
     * Deletes an endpoint and every delivery and attempt it has.
     *
     * The foreign keys cascade the same way. The explicit deletes make the
     * result the same on a server that has not added them yet.
     *
     * @param int $id The endpoint id.
     *
     * @throws WebhookProblem 404.
     *
     * @return void
     */
    public static function delete($id)
    {
        $endpoint = self::findOrFail($id);
        $endpointID = (int)$endpoint->get('id');
        self::$DB->transaction(
            static function () use ($endpoint, $endpointID) {
                self::$DB->query(
                    'DELETE `webhookAttempts` FROM `webhookAttempts` '
                    . 'JOIN `webhookDeliveries` ON `wdlID` = `watDeliveryID` '
                    . 'WHERE `wdlEndpointID` = :id',
                    [],
                    [':id' => $endpointID]
                );
                self::$DB->query(
                    'DELETE FROM `webhookDeliveries` '
                    . 'WHERE `wdlEndpointID` = :id',
                    [],
                    [':id' => $endpointID]
                );
                $endpoint->destroy();
            }
        );
    }

    /**
     * Queues one test delivery for one endpoint and no other.
     *
     * The event is marked fanned out, so the sender never copies it to
     * another endpoint. Its task id is a random negative number: no task has
     * one, and the unique key (task id, wire name) needs a fresh value for
     * each send.
     *
     * @param int $id The endpoint id.
     *
     * @throws WebhookProblem 404.
     *
     * @return int The delivery id.
     */
    public static function testSend($id)
    {
        $endpoint = self::findOrFail($id);
        $endpointID = (int)$endpoint->get('id');
        $when = self::niceDate('now');
        return (int)self::$DB->transaction(
            static function () use ($endpointID, $when) {
                $uuid = Outbox::uuid();
                $payload = json_encode(
                    Outbox::envelope(
                        $uuid,
                        self::TEST_WIRE,
                        $when,
                        ['endpoint' => $endpointID]
                    ),
                    JSON_UNESCAPED_SLASHES
                );
                $eventID = 0;
                for ($try = 0; $try < 5 && $eventID < 1; $try++) {
                    self::$DB->query(
                        'INSERT IGNORE INTO `webhookEvents` '
                        . '(`wevUuid`, `wevTaskID`, `wevWireName`, '
                        . '`wevPayload`, `wevOccurredAt`, `wevFannedOut`) '
                        . 'VALUES (:uuid, :tid, :wire, :payload, :at, 1)',
                        [],
                        [
                            ':uuid' => $uuid,
                            ':tid' => -random_int(1, 2147483647),
                            ':wire' => self::TEST_WIRE,
                            ':payload' => $payload,
                            ':at' => $when->format('Y-m-d H:i:s')
                        ]
                    );
                    if (self::$DB->affectedRows() > 0) {
                        $eventID = (int)self::$DB->insertId();
                    }
                }
                if ($eventID < 1) {
                    throw new \RuntimeException(
                        'webhook test event was not recorded'
                    );
                }
                self::$DB->query(
                    'INSERT INTO `webhookDeliveries` '
                    . '(`wdlEventID`, `wdlEndpointID`, `wdlState`, '
                    . '`wdlAttempts`, `wdlNextAttempt`) '
                    . "VALUES (:event, :endpoint, 'pending', 0, :at)",
                    [],
                    [
                        ':event' => $eventID,
                        ':endpoint' => $endpointID,
                        ':at' => $when->format('Y-m-d H:i:s')
                    ]
                );
                return (int)self::$DB->insertId();
            }
        );
    }

    /**
     * One page of an endpoint's deliveries, newest first.
     *
     * Each row is the delivery with its event, its last attempt, and
     * `attempts`, every attempt newest first (`attemptCount` is the count).
     * The response snippet and the error text of an attempt are in the row
     * only when the caller holds webhook.edit; without it both keys are
     * absent.
     *
     * @param int $id     The endpoint id.
     * @param int $start  The first row.
     * @param int $length The page size.
     *
     * @throws WebhookProblem 404.
     *
     * @return array [rows, total]
     */
    public static function deliveries($id, $start, $length)
    {
        $endpoint = self::findOrFail($id);
        $bind = [':endpoint' => (int)$endpoint->get('id')];
        $scoped = self::_scoped('webhookdelivery', '`wdlID`');
        $total = self::$DB->query(
            'SELECT COUNT(*) AS `n` FROM `webhookDeliveries` '
            . 'WHERE `wdlEndpointID` = :endpoint' . $scoped,
            [],
            $bind
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $found = self::$DB->query(
            'SELECT `wdlID` AS `id`, `wevUuid` AS `eventId`, '
            . '`wevWireName` AS `type`, `wdlState` AS `state`, '
            . '`wdlNextAttempt` AS `nextAttempt`, '
            . '`watStatus` AS `lastStatus`, '
            . '`watDurationMs` AS `lastDurationMs`, '
            . '`watResponse` AS `lastResponse` '
            . 'FROM `webhookDeliveries` '
            . 'JOIN `webhookEvents` ON `wevID` = `wdlEventID` '
            . 'LEFT JOIN `webhookAttempts` ON `watID` = ('
            . 'SELECT MAX(`watID`) FROM `webhookAttempts` '
            . 'WHERE `watDeliveryID` = `wdlID`) '
            . 'WHERE `wdlEndpointID` = :endpoint' . $scoped
            . ' ORDER BY `wdlID` DESC LIMIT ' . (int)$start . ', ' . (int)$length,
            [],
            $bind
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $snippet = self::maySeeSnippet();
        $found = is_array($found) ? $found : [];
        // Every attempt of the deliveries on this page, newest first: the
        // delivery log shows the whole history (ADR 0051 Decision 2), not
        // only the last answer. One query for the page, not one per row.
        $history = [];
        $ids = array_map('intval', array_column($found, 'id'));
        if ([] !== $ids) {
            $all = self::$DB->query(
                'SELECT `watDeliveryID` AS `delivery`, `watTime` AS `time`, '
                . '`watStatus` AS `status`, `watDurationMs` AS `durationMs`, '
                . '`watError` AS `error`, `watResponse` AS `response` '
                . 'FROM `webhookAttempts` WHERE `watDeliveryID` IN ('
                . implode(',', $ids) . ') ORDER BY `watID` DESC'
            )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
            foreach ((is_array($all) ? $all : []) as $a) {
                $item = [
                    'time' => (string)$a['time'],
                    'status' => (int)$a['status'],
                    'durationMs' => (int)$a['durationMs']
                ];
                if ($snippet) {
                    // Same rule as the last answer below: webhook.edit
                    // only. The error text can hold a guard reason that
                    // names an internal address, so it is gated with the
                    // response. Both are made valid UTF-8 for the encoder.
                    $item['error'] = self::_utf8((string)$a['error']);
                    $item['response'] = self::_utf8OrNull($a['response']);
                }
                $history[(int)$a['delivery']][] = $item;
            }
        }
        $rows = [];
        foreach ($found as $row) {
            $out = [
                'id' => (int)$row['id'],
                'eventId' => (string)$row['eventId'],
                'type' => (string)$row['type'],
                'state' => (string)$row['state'],
                // The rows of webhookAttempts, not wdlAttempts: a redeliver
                // sets wdlAttempts to 0 to restart the retry schedule, but
                // the attempts already made stay in the history.
                'attemptCount' => count($history[(int)$row['id']] ?? []),
                'nextAttempt' => null === $row['nextAttempt']
                    ? null
                    : (string)$row['nextAttempt'],
                'lastStatus' => null === $row['lastStatus']
                    ? null
                    : (int)$row['lastStatus'],
                'lastDurationMs' => null === $row['lastDurationMs']
                    ? null
                    : (int)$row['lastDurationMs'],
                'attempts' => $history[(int)$row['id']] ?? []
            ];
            // The page shows the time in the viewer's zone and date and time
            // format (#3154). REST keeps the stored value only.
            if (null !== $row['nextAttempt']
                && !\FOG\Router\Route::$apiRequest
            ) {
                $out['nextAttempt__display'] = FOGBase::formatTime(
                    (string)$row['nextAttempt'],
                    FOGBase::displayFormat('datetime')
                );
            }
            if ($snippet) {
                // The answer body is the endpoint's, not ours: it may not be
                // valid UTF-8, which would make the whole response fail to
                // encode.
                $out['lastResponse'] = self::_utf8OrNull($row['lastResponse']);
            }
            $rows[] = $out;
        }
        return [$rows, (int)($total[0]['n'] ?? 0)];
    }

    /**
     * Puts a dead or delivered delivery back to pending.
     *
     * @param int $deliveryID The delivery id.
     *
     * @throws WebhookProblem 404 for a delivery of an endpoint the caller
     *                        cannot see, 409 for one that is still pending.
     *
     * @return void
     */
    public static function redeliver($deliveryID)
    {
        $found = self::$DB->query(
            'SELECT `wdlEndpointID` AS `endpoint`, `wdlState` AS `state` '
            . 'FROM `webhookDeliveries` WHERE `wdlID` = :id',
            [],
            [':id' => (int)$deliveryID]
        )->fetch(\PDO::FETCH_ASSOC)->get();
        if (!is_array($found) || !isset($found['endpoint'])) {
            throw self::notFound();
        }
        // The delivery needs a visible endpoint. A plugin can also hide the
        // delivery alone.
        self::findOrFail((int)$found['endpoint']);
        if (!Authorization::objectInScope('webhookdelivery', (int)$deliveryID)) {
            throw self::notFound();
        }
        if (!in_array((string)$found['state'], ['dead', 'delivered'], true)) {
            throw new WebhookProblem(
                _('The delivery is still pending.'),
                409,
                'request.conflict'
            );
        }
        self::$DB->query(
            'UPDATE `webhookDeliveries` SET `wdlState` = \'pending\', '
            . '`wdlAttempts` = 0, `wdlNextAttempt` = :at '
            . 'WHERE `wdlID` = :id AND `wdlState` IN (\'dead\', \'delivered\')',
            [],
            [':at' => self::storageNow(), ':id' => (int)$deliveryID]
        );
        if (self::$DB->affectedRows() < 1) {
            // Another request moved it between the read and the write.
            throw new WebhookProblem(
                _('The delivery is still pending.'),
                409,
                'request.conflict'
            );
        }
    }

    /**
     * Puts several dead or delivered deliveries of ONE endpoint back to pending.
     *
     * The grid's "Redeliver selected". Every id has to belong to the named
     * endpoint, which the caller can see: a crafted id of another endpoint's
     * delivery answers 404 and nothing at all is changed, the same as an id
     * that does not exist. It is all or nothing for the same reason delete is
     * (the answer names one problem, not a half-done list): a delivery that is
     * still pending answers 409 and nothing is changed.
     *
     * @param int[] $deliveryIDs The delivery ids.
     * @param int   $endpointID  The endpoint they must all belong to.
     *
     * @throws WebhookProblem 404 for an endpoint the caller cannot see, an
     *                        empty list, any id that is not one of that
     *                        endpoint's, or one that a plugin hides; 409 for
     *                        one that is still pending.
     *
     * @return int How many deliveries were put back.
     */
    public static function redeliverMany(array $deliveryIDs, $endpointID)
    {
        self::findOrFail((int)$endpointID);
        $ids = array_values(
            array_unique(
                array_filter(
                    array_map('intval', $deliveryIDs),
                    function ($id) {
                        return $id > 0;
                    }
                )
            )
        );
        if ([] === $ids) {
            throw self::notFound();
        }
        $bind = [':endpoint' => (int)$endpointID];
        $marks = [];
        foreach ($ids as $i => $id) {
            $marks[] = ':d' . $i;
            $bind[':d' . $i] = $id;
        }
        $in = implode(', ', $marks);
        $found = self::$DB->query(
            'SELECT `wdlID` AS `id`, `wdlState` AS `state` '
            . 'FROM `webhookDeliveries` WHERE `wdlEndpointID` = :endpoint '
            . 'AND `wdlID` IN (' . $in . ')',
            [],
            $bind
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
        $found = is_array($found) ? $found : [];
        // A plugin can hide one delivery of a visible endpoint, as in
        // redeliver(). It gets the answer of a missing one.
        $hidden = array_filter($ids, static function ($id) {
            return !Authorization::objectInScope('webhookdelivery', $id);
        });
        if ($hidden || count($found) !== count($ids)) {
            throw new WebhookProblem(
                _('No such delivery.'),
                404,
                'webhook.not_found'
            );
        }
        foreach ($found as $row) {
            if (!in_array((string)$row['state'], ['dead', 'delivered'], true)) {
                throw self::_stillPending();
            }
        }
        // One transaction, so a delivery that moved between the read and the
        // write rolls the others back too: all or nothing.
        $bind[':at'] = self::storageNow();
        self::$DB->transaction(
            function () use ($in, $bind, $ids) {
                self::$DB->query(
                    'UPDATE `webhookDeliveries` SET `wdlState` = \'pending\', '
                    . '`wdlAttempts` = 0, `wdlNextAttempt` = :at '
                    . 'WHERE `wdlEndpointID` = :endpoint AND `wdlID` IN (' . $in . ') '
                    . 'AND `wdlState` IN (\'dead\', \'delivered\')',
                    [],
                    $bind
                );
                if (self::$DB->affectedRows() < count($ids)) {
                    throw self::_stillPending();
                }
            }
        );
        return count($ids);
    }

    /**
     * The refusal for a delivery that has not settled.
     *
     * @return WebhookProblem
     */
    private static function _stillPending(): WebhookProblem
    {
        return new WebhookProblem(
            _('The delivery is still pending.'),
            409,
            'request.conflict'
        );
    }

    /**
     * When the sender last ran, as the viewer reads it.
     *
     * @return string|null Null when the sender class cannot say, or has not
     *                     run.
     */
    public static function senderLastRun()
    {
        $path = \FOG\Service\WebhookSender::lastRunPath();
        $mtime = is_file($path) ? @filemtime($path) : false;
        if (false === $mtime) {
            return null;
        }
        return self::formatTime(
            new \DateTime('@' . (int)$mtime),
            'Y-m-d H:i:s'
        );
    }
}
