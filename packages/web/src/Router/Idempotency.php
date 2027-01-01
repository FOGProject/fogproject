<?php
/**
 * The Idempotency-Key of the REST API: one run for each (user, key).
 *
 * PHP version 7.4+
 *
 * @category Idempotency
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Auth\TokenScope;
use FOG\Base\FOGBase;
use FOG\Db\PDODB;
use FOG\Items\BootPin;
use FOG\Webhook\SecretBox;

/**
 * Makes a retried POST safe.
 *
 * WHO READS THE HEADER. On v1 and the unversioned routes: the generic create
 * and the task create, which call begin() first, and the routes of
 * Route::IDEMPOTENT_POST_ROUTES, for which the dispatcher does. The routes of
 * Route::IDEMPOTENT_POST_EXCLUDED ignore it. On v2: every POST (V2Router).
 *
 * FLOW
 *  1. No header: nothing happens. A header that is empty, longer than 255
 *     characters or not printable ASCII answers 400 `idempotency.key_invalid`.
 *  2. The request hash is sha256(METHOD "\n" logical path "\n" raw body), with
 *     "v1\n" or "v2\n" in front on a versioned request. That hash is hashed
 *     again with the access of the caller: see ACCESS.
 *  3. INSERT IGNORE one row for (user, key) with a NULL status. If it was
 *     inserted this request owns the key and runs. Every
 *     answer leaves through Route::sendResponse(), which calls finish(). It
 *     stores the status, the Content-Type and the body. A 5xx, a 401, a 403
 *     or a 404 deletes the row instead when the request changed nothing. The
 *     client may retry, and the caller can get the access later. See CHANGES.
 *  4. The row existed. A different hash answers 422 `idempotency.key_reused`.
 *     An object of the path that the caller may not see now answers the
 *     refusal of a new request. A NULL status answers 409
 *     `idempotency.in_progress` with Retry-After: 1. Otherwise the stored
 *     status and body are sent again, with the original Content-Type and
 *     `Idempotent-Replayed: true`.
 *
 * The principal is the acting user id, whether the request came by token,
 * basic auth or session. A key never crosses users: it is half of the unique
 * index.
 *
 * SECRETS. A v2 POST whose answer holds a secret (a webhook, a boot PIN, an
 * agent token) stores its answer sealed by SecretBox. The key of SecretBox is
 * not in the database. Only the same caller gets the answer back, for the same
 * 24 hours. The request hash also covers the OAuth client or user, so another
 * OAuth client of the same user gets 422. With no key file the request
 * answers 503 before it runs. An answer that cannot be sealed is never stored
 * in clear. v1 is frozen: its routes that answer a secret ignore the header.
 *
 * ACCESS. A stored answer goes only to a caller with the access of the one
 * that made it (#4143). begin() runs before the handler, so the checks inside
 * a handler do not guard a replay. Two rules do, for every route:
 *  - The request hash covers the access of the caller: the scope list of the
 *    token, the permissions, and the sites. See _access(). After a change of
 *    any of them the same key answers 422, and nothing runs. The hash does not
 *    say which part differs, or if the change matters to this route. So a
 *    caller whose other rights changed gets the 422 too. That is safe, and a
 *    second run is not. When the access is back, so is the answer.
 *  - The object that the path names is checked again before the answer is sent:
 *    see _hidden(). It finds what is not about the caller. Examples are a host
 *    that moved to another site and a webhook with another owner. A plugin can
 *    also refuse one object (OBJECT_SCOPE_CHECK).
 * Three creates of v2 are asked again too: see _lost(). A boot PIN and a
 * restore name their object only in the body. A webhook can get another owner.
 * Other creates are not asked. A new host is in no site yet, and its creator
 * must get the stored answer on a retry.
 *
 * A row whose hash has no access answers 422. Its request does not run again.
 *
 * RETENTION. 24 hours. Every insert first deletes up to 500 older rows, so
 * there is no daemon. begin() also treats a row older than 24 hours that the
 * clean-up has not reached yet as absent, so an old key never replays.
 *
 * CHANGES. After a committed change a repeat never runs the change again
 * (#4158). PDODB records the change: see PDODB::sawStatement(). No handler has
 * to say it. Then a 5xx, a 401, a 403 and a 404 are stored too. Work that a
 * failure undid counts as a change, because the undo can be incomplete. A
 * database rollback is complete, and does not count.
 *
 * A REQUEST THAT DIES. A process can end without an answer: a fatal error, or
 * an exit that does not go through sendResponse(). A shutdown function deletes
 * the row of such a request when it changed nothing. Otherwise the row stays
 * NULL, and a repeat gets the 409 for 24 hours.
 *
 * A MISSING OBJECT. On v2 a POST whose path names no object the caller may see
 * is a 404, and it never owns a key (#3769). When the object was deleted after
 * the first request, a repeat still gets the stored answer. It gets the 409
 * when the first one still runs. When the object is hidden now, the repeat is
 * the 404. Any other key is ignored: one that was
 * claimed, compared or refused would tell a missing object from a hidden one.
 *
 * WHEN THE STORE CANNOT BE USED. A client that sends the header relies on it.
 * If the table cannot be read, the request answers 503 `server.unavailable`
 * and does not run. Running it without the protection would let a retry
 * create a second object while the client believes it is safe. (The rate
 * limiter does the opposite and fails open, because it protects the server
 * and not the client.)
 *
 * @category Idempotency
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Idempotency extends FOGBase
{
    /**
     * The $_SERVER key of the header.
     */
    const SERVER_KEY = 'HTTP_IDEMPOTENCY_KEY';
    /**
     * The longest key, in characters.
     */
    const MAX_KEY = 255;
    /**
     * How long a stored answer is kept, in hours.
     */
    const RETAIN_HOURS = 24;
    /**
     * How many old rows one insert deletes at most.
     */
    const PRUNE_LIMIT = 500;
    /**
     * The v2 creates whose replay asks for the new object: see _lost().
     */
    const ASKED_CREATES = ['bootpin', 'imagerestore', 'webhookendpoint'];
    /**
     * The id of the row this request owns, or null.
     *
     * @var int|null
     */
    private static $_row = null;
    /**
     * Whether the answer of this request holds a secret, so it is sealed.
     *
     * @var bool
     */
    private static $_sealed = false;
    /**
     * Whether the shutdown function is registered.
     *
     * @var bool
     */
    private static $_registered = false;
    /**
     * Reads the header.
     *
     * @return string|null The trimmed value, or null when the request sent
     *                     no such header.
     */
    private static function _key()
    {
        return Route::requestHeader(self::SERVER_KEY);
    }
    /**
     * Deletes one row of the store.
     *
     * The one DELETE by id: a 5xx answer, a request that died, and an expired
     * row all end in it.
     *
     * @param int $id The row id.
     *
     * @throws \PDOException when the table cannot be used.
     *
     * @return void
     */
    private static function _forget($id)
    {
        self::$DB->link()
            ->prepare('DELETE FROM `apiIdempotencyKeys` WHERE `ikID` = :id')
            ->execute([':id' => (int)$id]);
    }
    /**
     * The access of the caller now, as text: see ACCESS above.
     *
     * Full access is one value. A user with '*' has every permission and no
     * site limit, so no other change matters for that user. The
     * sites count only when they limit the caller.
     *
     * @throws \RuntimeException when it cannot be read. An empty list from a
     *                           failed read is not the access of the caller.
     * @throws \JsonException    when it cannot be written as text.
     *
     * @return string
     */
    private static function _access()
    {
        $user = (int)self::$FOGUser->get('id');
        $held = Authorization::getPermissions();
        $sites = null;
        if (Authorization::isUnrestricted()) {
            $held = ['*'];
        } elseif (SiteScope::sitesInUse() && !SiteScope::isUnscoped($user)) {
            $sites = SiteScope::userSiteIDs($user);
            sort($sites);
        }
        if (Authorization::permissionsUnreadable($user)
            || SiteScope::sitesUnreadable($user)
            || SiteScope::boundaryUnreadable($user)
        ) {
            throw new \RuntimeException('the access of the caller could not be read');
        }
        sort($held);

        return json_encode(
            [TokenScope::boundScopes(), TokenScope::isClientToken(), $held, $sites],
            JSON_THROW_ON_ERROR
        );
    }
    /**
     * The class and the id of the object that the path of this request names.
     *
     * The gates of Route::runMatches() judge a v1 route with a class in its
     * path before the key. So only the fixed routes of v1 have one here. A create has none on any version, because its path names no
     * object. See _lost() for the creates that need a check.
     *
     * @return array [class, id], or ['', 0] for none.
     */
    private static function _object()
    {
        $params = (array)(Route::$matches['params'] ?? []);
        $class = ApiVersion::isV2()
            ? (string)($params['class'] ?? '')
            : (string)(Route::IDEMPOTENT_POST_ROUTES[Route::$matches['name'] ?? ''] ?? '');
        $id = (int)($params['id'] ?? 0);

        return '' === $class || $id < 1 ? ['', 0] : [$class, $id];
    }
    /**
     * Whether an object is there, and the caller may not see it now.
     *
     * V2Router makes the same two checks for each request. A webhook is judged
     * by its owner, and an enrollment by its host. Every object is judged by
     * its site and by a plugin. An object that was deleted is not
     * hidden: the caller had it when the answer was stored.
     *
     * @param string $class The lowercased class, '' for none.
     * @param int    $id    The id.
     * @param bool   $gone  Whether V2Router found already that it is missing
     *                      or hidden.
     *
     * @throws \PDOException when it cannot be read.
     *
     * @return bool
     */
    private static function _hidden($class, $id, $gone)
    {
        if ('' === $class) {
            return false;
        }
        // V2Router made both checks before begin().
        if (!$gone
            && (ApiVersion::isV2()
            || (Authorization::objectInScope($class, $id)
            && null === V2Handler::missing(['class' => $class, 'method' => 'POST'], $id)))
        ) {
            return false;
        }
        $vars = RouteRead::_classVars($class);
        $select = self::$DB->link()->prepare(
            sprintf('SELECT 1 FROM `%s` WHERE `%s` = :id', $vars['databaseTable'], $vars['databaseFields']['id'])
        );
        $select->execute([':id' => $id]);
        $there = false !== $select->fetchColumn();
        $select->closeCursor();

        return $there;
    }
    /**
     * The refusal of a stored create of v2, when the caller may not see the
     * object that it made. An object that was deleted is refused too.
     *
     * A boot PIN is judged by its image or its session. A restore is judged by
     * its image. When the caller may not use that one now, the answer is the
     * refusal of a new request, which names the field. In every other case it
     * is the refusal of a changed access: a webhook, and a deleted object.
     *
     * A read that fails is a 503. It does not say that the object is hidden.
     *
     * @param array  $existing The stored row, with the body in clear.
     * @param string $body     The raw body of this request.
     *
     * @return RouteProblem|null Null when the answer can be sent again.
     */
    private static function _lost(array $existing, $body)
    {
        $params = (array)(Route::$matches['params'] ?? []);
        $class = (string)($params['class'] ?? '');
        if (!ApiVersion::isV2()
            || (int)($params['id'] ?? 0) > 0
            || !in_array($class, self::ASKED_CREATES, true)
            || HTTPResponseCodes::HTTP_CREATED !== (int)$existing['ikStatus']
        ) {
            return null;
        }
        $id = json_decode((string)$existing['ikBody'], true)['id'] ?? null;
        $given = (array)json_decode((string)$body, true);
        try {
            // In a transaction a failed read throws. Outside one it is a no.
            $seen = self::$DB->transaction(static function () use ($class, $id, $given) {
                // has() also asks if the row is there: visible() does not
                // for a caller with no boundary.
                if (!is_int($id) || !V2Scope::has($class, $id) || !V2Scope::visible($class, $id)) {
                    return false;
                }

                // A session can hold a host of another site. visible() still
                // shows the creator their own PIN, so they can end it (#3535).
                // A new PIN is refused then, so the stored one is too.
                return !isset($given['multicastSessionId'])
                    || BootPin::mayUseSession($given['multicastSessionId']);
            });
            if (!$seen && SiteScope::boundaryUnreadable((int)self::$FOGUser->get('id'))) {
                throw new \RuntimeException('the sites of the new object could not be read');
            }
        } catch (\Throwable $e) {
            Problem::logInternal($e, 'idempotency replay');

            return RouteProblem::coded(
                HTTPResponseCodes::HTTP_SERVICE_UNAVAILABLE,
                'server.unavailable',
                _('The idempotency store is not available.')
            );
        }
        if ($seen) {
            return null;
        }
        foreach (['imageId', 'multicastSessionId', 'sourceImageId'] as $name) {
            $named = $given[$name] ?? null;
            if (!is_int($named)) {
                continue;
            }
            $usable = 'multicastSessionId' === $name
                ? BootPin::mayUseSession($named)
                : Authorization::objectInScope('image', $named) && null === V2Entity::missing(['images', 'imageID'], [$named]);
            if (!$usable) {
                return V2Entity::refuse([V2Entity::noReference($name, $named)]);
            }
        }

        return RouteProblem::coded(
            HTTPResponseCodes::HTTP_UNPROCESSABLE_ENTITY,
            'idempotency.key_reused',
            self::_reusedText()
        );
    }
    /**
     * The text of the 422 `idempotency.key_reused`.
     *
     * @return string
     */
    private static function _reusedText()
    {
        return _('This Idempotency-Key was used for a different request, or with other access rights. This request did not run. The first request with this key may have run.');
    }
    /**
     * Starts the request: refuses it, replays it, or lets it run as the owner
     * of its key.
     *
     * @param string $method The HTTP method.
     * @param string $path   The logical request path (ADR 0050), so the
     *                       v1 and unversioned spellings are one. A v2 path
     *                       keeps its prefix.
     * @param string $body   The raw request body.
     * @param string $v1Base For a v1 or v2 request, the URL of its class
     *                       collection (no trailing slash); null otherwise.
     *                       It rebuilds Location when a 201 is replayed. It
     *                       is '' when the new object is not of that class,
     *                       so its replay has no such Location. Such
     *                       a request also carries its version in the
     *                       fingerprint, so a key reused across the prefixes
     *                       is a mismatch.
     * @param bool   $sealed Whether the answer holds a secret.
     * @param bool   $gone   Whether the caller answers 404 for the object of
     *                       the path: see A MISSING OBJECT above.
     *
     * @return void
     */
    public static function begin($method, $path, $body, $v1Base = null, $sealed = false, $gone = false)
    {
        $key = self::_key();
        if (null === $key) {
            return;
        }
        if (1 !== preg_match('/^[\x20-\x7e]{1,' . self::MAX_KEY . '}$/', $key)) {
            if ($gone) {
                return;
            }
            Route::refuse(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                'idempotency.key_invalid',
                sprintf(
                    _('The Idempotency-Key must be 1 to %d printable ASCII characters.'),
                    self::MAX_KEY
                )
            );
        }
        $user = (int)self::$FOGUser->get('id');
        // Only a versioned request carries its version in the fingerprint.
        $hash = hash(
            'sha256',
            (ApiVersion::isV2() ? "v2\n" : (null === $v1Base ? '' : "v1\n")) . $method . "\n" . $path . "\n" . $body
        );
        if ($sealed) {
            if (null === SecretBox::key()) {
                if ($gone) {
                    return;
                }
                Route::refuse(
                    HTTPResponseCodes::HTTP_SERVICE_UNAVAILABLE,
                    'server.unavailable',
                    _('The server has no key to seal the stored answer. Run the FOG installer, or send the request without an Idempotency-Key.')
                );
            }
            // The row is one for each user and key. A secret goes only to the
            // caller that made it: see SECRETS above.
            $hash = hash('sha256', $hash . "\n" . RouteAuth::bearerPrincipal());
        }
        self::$_sealed = (bool)$sealed;
        $existing = null;
        $hidden = false;
        list($class, $id) = self::_object();
        try {
            // Only for the caller's access of that time: see ACCESS above.
            $hash = hash('sha256', $hash . "\n" . self::_access());
            $existing = $gone ? self::_stored($user, $key, $hash) : self::_claim($user, $key, $hash);
            $hidden = null !== $existing
                && hash_equals((string)$existing['ikRequestHash'], $hash)
                && self::_hidden($class, $id, $gone);
        } catch (\Throwable $e) {
            Problem::logInternal($e, 'idempotency store');
            Route::refuse(
                HTTPResponseCodes::HTTP_SERVICE_UNAVAILABLE,
                'server.unavailable',
                _('The idempotency store is not available.')
            );
        }
        if (null === $existing) {
            // This request owns the key and runs, or its object is gone.
            return;
        }
        if (!hash_equals((string)$existing['ikRequestHash'], $hash)) {
            Route::refuse(
                HTTPResponseCodes::HTTP_UNPROCESSABLE_ENTITY,
                'idempotency.key_reused',
                self::_reusedText()
            );
        }
        if ($hidden) {
            if ($gone) {
                // V2Router answers its 404.
                return;
            }
            // What the handler of a v1 route answers a new request. The
            // webhook routes answer 404 `webhook.not_found` for both classes.
            // The removal of a seat looks for the host in a list first. The
            // decision on an enrollment has its own 404, and so has the
            // install of a plugin on v1.
            if ('agentenrollment' === $class) {
                RouteResponse::sendProblem(
                    new ReadScope(),
                    RouteProblem::runtime(new \RuntimeException('no such enrollment', HTTPResponseCodes::HTTP_NOT_FOUND))
                );
            }
            if ('plugin' === $class && null !== $v1Base) {
                RouteResponse::sendProblem(
                    new ReadScope(),
                    RouteProblem::message(_('Plugin not found'), HTTPResponseCodes::HTTP_NOT_FOUND)
                );
            }
            $isWebhook = 0 === strpos($class, 'webhook');
            if (!$isWebhook && ('host' !== $class || count(Route::getIds('host', ['id' => $id], 'id')))) {
                Authorization::requireApiObjectScope($class, $id);
            }
            Route::sendResponse(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                Problem::notFound($isWebhook ? 'webhook' : $class)
            );
        }
        if (null === $existing['ikStatus']) {
            Route::refuse(
                HTTPResponseCodes::HTTP_CONFLICT,
                'idempotency.in_progress',
                _('The first request with this Idempotency-Key is still running, or it ended without an answer.'),
                ['Retry-After: 1']
            );
        }
        if ($sealed) {
            $existing['ikBody'] = SecretBox::decrypt($existing['ikBody']);
            // The cipher has no check of its own: another key gives noise.
            if (!is_array(json_decode((string)$existing['ikBody'], true))) {
                Route::refuse(
                    HTTPResponseCodes::HTTP_SERVICE_UNAVAILABLE,
                    'server.unavailable',
                    _('The stored answer cannot be opened: the key of the server changed. The first request did run.')
                );
            }
        }
        $lost = self::_lost($existing, $body);
        if (null !== $lost) {
            // V2Router sends it.
            throw $lost;
        }
        // A boot PIN and an agent token have no URL of their own.
        $located = !$sealed || V2Routes::hasTag((string)(Route::$matches['params']['class'] ?? ''));
        // The same request again: send the stored answer. Not through
        // sendResponse(), so the answer is not stored a second time.
        if (!headers_sent()) {
            header('Idempotent-Replayed: true');
            if ($sealed) {
                header('Cache-Control: no-store');
            }
            // The stored answer holds no headers: a v1 create answered 201
            // with a Location, so the replay rebuilds it from the stored id.
            if (null !== $v1Base && $located && 201 === (int)$existing['ikStatus']) {
                $stored = json_decode((string)$existing['ikBody'], true);
                $newId = is_array($stored) ? ($stored['id'] ?? null) : null;
                if (is_int($newId) && '' !== $v1Base) {
                    header('Location: ' . $v1Base . '/' . $newId);
                } elseif (is_array($stored)
                    && is_array($stored['tasks'] ?? null)
                    && 1 === count($stored['tasks'])
                    && is_int($stored['tasks'][0]['id'] ?? null)
                ) {
                    // A task create answers {"tasks": [...]}, and its
                    // Location is the url the stored body already holds for
                    // the one task. Only a 201 gets here: a 200 (a reused
                    // task, or no task) never sent a Location.
                    $url = $stored['tasks'][0]['url'] ?? null;
                    if (is_string($url)) {
                        header('Location: ' . $url);
                    }
                }
            }
        }
        HTTPResponseCodes::breakHead(
            (int)$existing['ikStatus'],
            (string)$existing['ikBody'],
            (string)$existing['ikContentType']
        );
    }
    /**
     * Reads the row for (user, key), past retention or not.
     *
     * @param int    $user The acting user id.
     * @param string $key  The key.
     *
     * @throws \PDOException when the table cannot be used.
     *
     * @return array|null
     */
    private static function _row($user, $key)
    {
        $select = self::$DB->link()->prepare(
            'SELECT `ikID`, `ikRequestHash`, `ikStatus`, `ikContentType`, `ikBody`, '
            . '(`ikCreated` < (NOW() - INTERVAL ' . (int)self::RETAIN_HOURS . ' HOUR)) AS `ikExpired` '
            . 'FROM `apiIdempotencyKeys` WHERE `ikUserID` = :user AND `ikKey` = :key'
        );
        $select->execute([':user' => $user, ':key' => $key]);
        $row = $select->fetch(\PDO::FETCH_ASSOC);
        $select->closeCursor();

        return is_array($row) ? $row : null;
    }
    /**
     * Reads the row of the same request, and claims nothing.
     *
     * @param int    $user The acting user id.
     * @param string $key  The key.
     * @param string $hash The request hash.
     *
     * @throws \PDOException when the table cannot be used.
     *
     * @return array|null Null for no row, for one past retention and for the
     *                    row of a different request.
     */
    private static function _stored($user, $key, $hash)
    {
        $row = self::_row($user, $key);

        return null !== $row && '1' !== (string)$row['ikExpired'] && hash_equals((string)$row['ikRequestHash'], $hash)
            ? $row
            : null;
    }
    /**
     * Inserts the row for (user, key), or reads the row that is there.
     *
     * @param int    $user The acting user id.
     * @param string $key  The key.
     * @param string $hash The request hash.
     *
     * @throws \PDOException when the table cannot be used.
     *
     * @return array|null The existing row, or null when this call inserted
     *                    its own and now owns the key.
     */
    private static function _claim($user, $key, $hash)
    {
        $pdo = self::$DB->link();
        // Delete a bounded batch of rows past retention first. The batch is
        // bounded so one request never pays for a large backlog.
        $pdo->exec(
            'DELETE FROM `apiIdempotencyKeys` WHERE `ikCreated` < '
            . '(NOW() - INTERVAL ' . (int)self::RETAIN_HOURS . ' HOUR) '
            . 'LIMIT ' . (int)self::PRUNE_LIMIT
        );
        // Two tries: a row that vanishes between the INSERT IGNORE and the
        // SELECT (its owner died, or the clean-up took it) is inserted again.
        for ($try = 0; $try < 2; $try++) {
            $insert = $pdo->prepare(
                'INSERT IGNORE INTO `apiIdempotencyKeys` '
                . '(`ikUserID`, `ikKey`, `ikRequestHash`) VALUES (:user, :key, :hash)'
            );
            $insert->execute([':user' => $user, ':key' => $key, ':hash' => $hash]);
            if (1 === $insert->rowCount()) {
                self::_own((int)$pdo->lastInsertId());

                return null;
            }
            $row = self::_row($user, $key);
            if (null === $row) {
                continue;
            }
            if ('1' !== (string)$row['ikExpired']) {
                return $row;
            }
            // Past retention but not yet reached by the bounded clean-up: it
            // is absent. Delete it and claim the key again.
            self::_forget((int)$row['ikID']);
        }

        // Inserted by nobody and read by nobody twice: the store is not
        // behaving, and nothing can be promised.
        throw new \RuntimeException('the idempotency row could not be claimed');
    }
    /**
     * Records that this request owns a row, and arms the clean-up for a
     * request that ends without an answer.
     *
     * @param int $id The row id.
     *
     * @return void
     */
    private static function _own($id)
    {
        self::$_row = $id;
        PDODB::watchChanges();
        if (self::$_registered) {
            return;
        }
        self::$_registered = true;
        register_shutdown_function(
            static function () {
                // finish() clears the row. A row still held here means no
                // answer went through sendResponse(). With no change, delete
                // it so the key is not stuck on 409 for a day.
                if (null === self::$_row) {
                    return;
                }
                $id = self::$_row;
                self::$_row = null;
                try {
                    self::$DB->rollBackAbandoned();
                    if (!PDODB::hasChanged()) {
                        self::_forget($id);
                    }
                } catch (\Throwable $e) {
                    error_log('FOG API: idempotency row not released: ' . self::shortName($e));
                }
            }
        );
    }
    /**
     * Whether this request owns a key that has no answer yet.
     *
     * @return bool
     */
    public static function owns()
    {
        return null !== self::$_row;
    }
    /**
     * Stores the answer of the request that owns a key.
     *
     * Called by Route::sendResponse() just before the answer is sent, after
     * a problem body is built. A 5xx, a 401, a 403 or a 404 of a request that
     * changed nothing deletes the row, so the client may retry. Any other
     * answer is stored: a retry of a 400 or a 409 gets the same refusal.
     *
     * @param int         $status      The status being sent.
     * @param string      $body        The body being sent.
     * @param string|null $contentType The Content-Type being sent. Null reads
     *                                 it from the headers.
     *
     * @return void
     */
    public static function finish($status, $body, $contentType = null)
    {
        if (null === self::$_row) {
            return;
        }
        if (null === $contentType) {
            $line = RouteResponse::_contentType() ?? RouteResponse::_defaultContentType();
            $contentType = trim(substr($line, strlen('Content-Type:')));
        }
        $id = self::$_row;
        self::$_row = null;
        try {
            $pdo = self::$DB->link();
            // These answers contain a current, caller-scoped task snapshot.
            // Recompute it on a later request with the same key.
            if (409 === (int)$status && 'task.active_conflict' === (json_decode((string)$body, true)['code'] ?? null)) {
                self::_forget($id);
                return;
            }
            $refusals = [
                HTTPResponseCodes::HTTP_UNAUTHORIZED,
                HTTPResponseCodes::HTTP_FORBIDDEN,
                HTTPResponseCodes::HTTP_NOT_FOUND
            ];
            if (!PDODB::hasChanged() && ((int)$status >= 500 || in_array((int)$status, $refusals, true))) {
                self::_forget($id);

                return;
            }
            $pdo->prepare(
                'UPDATE `apiIdempotencyKeys` SET `ikStatus` = :status, '
                . '`ikContentType` = :type, `ikBody` = :body WHERE `ikID` = :id'
            )->execute(
                [
                    ':status' => (int)$status,
                    ':type' => (string)$contentType,
                    // encrypt() throws with no key, and nothing is stored.
                    ':body' => self::$_sealed ? SecretBox::encrypt($body) : (string)$body,
                    ':id' => $id
                ]
            );
        } catch (\Throwable $e) {
            // The answer still goes out. The row stays NULL, and the
            // shutdown function is no longer armed for it, so a retry
            // answers 409 until the 24 hour clean-up reaches it.
            error_log('FOG API: idempotency answer not stored: ' . self::shortName($e));
        }
    }
}
