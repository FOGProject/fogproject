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

use FOG\Auth\TokenScope;
use FOG\Base\FOGBase;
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
 *     "v1\n" or "v2\n" in front on a versioned request. On v2 it also covers
 *     the token's scope list: see TOKEN SCOPES.
 *  3. INSERT IGNORE one row for (user, key) with a NULL status. If it was
 *     inserted this request owns the key and runs. finish() is called from
 *     Route::sendResponse(), the one place every answer leaves through, and
 *     stores the status, the Content-Type and the body. A 5xx deletes the row
 *     instead, so the client may retry.
 *  4. The row existed. A different hash answers 422 `idempotency.key_reused`.
 *     A NULL status answers 409 `idempotency.in_progress` with Retry-After: 1.
 *     Otherwise the stored status and body are sent again, with the original
 *     Content-Type and `Idempotent-Replayed: true`.
 *
 * The principal is the acting user id, whether the request came by token,
 * basic auth or session. A key never crosses users: it is half of the unique
 * index.
 *
 * SECRETS. A v2 POST whose answer holds a secret (a webhook, a boot PIN, an
 * agent token) stores its answer sealed by SecretBox, with a key that is not
 * in the database. The same caller gets it back for the same 24 hours, and
 * nobody else: the request hash also covers the OAuth client or user and the token's
 * scope list, so another OAuth client of the same user, or a token with other
 * scopes, gets 422. With no key file the request answers 503 before it runs.
 * An answer that cannot be sealed is never stored in clear. v1 is frozen: its
 * routes that answer a secret ignore the header.
 *
 * TOKEN SCOPES. On v2 the request hash of every POST covers the token's scope
 * list. The preview of an engine change names folders and nodes only to a token
 * with image.delete (#3858), so a narrower token of the same user must not get
 * the stored answer of a wider one. It gets 422. v1 is frozen, and there the
 * preview is a GET, which stores nothing.
 *
 * RETENTION. 24 hours. Every insert first deletes up to 500 older rows, so
 * there is no daemon. begin() also treats a row older than 24 hours that the
 * clean-up has not reached yet as absent, so an old key never replays.
 *
 * A REQUEST THAT DIES. A process that ends without an answer (a fatal error,
 * or an exit that does not go through sendResponse) would leave a NULL row
 * and the key would answer 409 for 24 hours. A shutdown function deletes the
 * row of a request that was never finished.
 *
 * A MISSING OBJECT. On v2 a POST whose path names no object the caller may see
 * is a 404, and it never owns a key (#3769). A repeat of a request that ran
 * while the object was there still gets its stored answer, or the 409 when the
 * first one still runs. Any other key is ignored: one that was claimed, compared
 * or refused would tell a missing object from a hidden one.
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
        // Only a versioned request carries its version in the fingerprint, so
        // the unversioned fingerprints are the ones stored before v1 existed.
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
            $hash = hash(
                'sha256',
                $hash . "\n" . RouteAuth::bearerPrincipal() . "\n" . json_encode(TokenScope::boundScopes())
            );
        } elseif (ApiVersion::isV2()) {
            // Some answers show more to a wider token: see TOKEN SCOPES above.
            $hash = hash('sha256', $hash . "\n" . json_encode(TokenScope::boundScopes()));
        }
        self::$_sealed = (bool)$sealed;
        $existing = null;
        try {
            $existing = $gone ? self::_stored($user, $key, $hash) : self::_claim($user, $key, $hash);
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
                _('This Idempotency-Key was used for a different request.')
            );
        }
        if (null === $existing['ikStatus']) {
            Route::refuse(
                HTTPResponseCodes::HTTP_CONFLICT,
                'idempotency.in_progress',
                _('A request with this Idempotency-Key is still running.'),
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
        if (self::$_registered) {
            return;
        }
        self::$_registered = true;
        register_shutdown_function(
            static function () {
                // finish() clears the row. A row still held here means no
                // answer went through sendResponse(): delete it so the key is
                // not stuck on 409 for a day.
                if (null === self::$_row) {
                    return;
                }
                $id = self::$_row;
                self::$_row = null;
                try {
                    self::_forget($id);
                } catch (\Throwable $e) {
                    error_log('FOG API: idempotency row not released: ' . self::shortName($e));
                }
            }
        );
    }
    /**
     * Stores the answer of the request that owns a key.
     *
     * Called by Route::sendResponse() just before the answer is sent, after
     * a problem body is built. A 5xx deletes the row so the client may retry.
     * Any other status, 4xx included, is stored: a retry of a request that
     * the server refused gets the same refusal.
     *
     * @param int    $status      The status being sent.
     * @param string $body        The body being sent.
     * @param string $contentType The Content-Type being sent.
     *
     * @return void
     */
    public static function finish($status, $body, $contentType)
    {
        if (null === self::$_row) {
            return;
        }
        $id = self::$_row;
        self::$_row = null;
        try {
            $pdo = self::$DB->link();
            if ((int)$status >= 500) {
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
