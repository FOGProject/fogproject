<?php
/**
 * The OAuth 2.0 token endpoint: the client credentials grant only.
 *
 * PHP version 7.4+
 *
 * @category OAuthToken
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

use FOG\Audit\Audit;
use FOG\Auth\Authorization;
use FOG\Base\FOGBase;
use FOG\Items\APIToken;
use FOG\Items\OAuthClient;
use FOG\Items\User;

/**
 * POST /fog/api/v1/oauth/token (ADR 0054 D1).
 *
 * RFC 6749 section 4.4 and section 5 govern. An OAuth client library parses
 * exactly the RFC body, so this route answers {"error", "error_description"}
 * as application/json, the one exception to ADR 0049's problem documents. A
 * 404, 405, 429 or 5xx keeps the problem document. Every answer, success or
 * error, carries Cache-Control: no-store.
 *
 * The route is unauthenticated, so the router gives it no failed-credential
 * limit (Route::__construct() counts only the anonymous bucket). This class
 * applies the limit itself (D7): RateLimit::refuseBlockedSource() with the
 * identity oauth:<client_id> BEFORE authenticate(), and RateLimit::
 * authFailed() on every invalid_client.
 *
 * The request is read from a plain array the router builds, so the parsing
 * here never touches a superglobal. The secret is read from the parsed raw
 * body, exactly as sent.
 *
 * @category OAuthToken
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class OAuthToken extends FOGBase
{
    /**
     * The live tokens one client may hold (ADR 0054 D5). A constant: it
     * becomes a setting only if a real client needs more.
     *
     * @var int
     */
    const MAX_LIVE_TOKENS = 100;

    /**
     * The largest request body read, in bytes. A client credentials request is
     * a few hundred bytes.
     *
     * @var int
     */
    const MAX_BODY = 8192;

    /**
     * How long an expired client token stays before the cleanup deletes it.
     *
     * @var int
     */
    const CLEANUP_AFTER = 86400;

    /**
     * The most rows one cleanup deletes.
     *
     * @var int
     */
    const CLEANUP_LIMIT = 100;

    /**
     * The one content type the endpoint reads (RFC 6749 section 3.2).
     *
     * @var string
     */
    const FORM = 'application/x-www-form-urlencoded';

    /**
     * What a failed authentication is audited and answered as. Every
     * client-authentication failure is this one code, so the answer tells a
     * caller nothing about which part failed.
     *
     * @var string
     */
    const INVALID_CLIENT = 'invalid_client';

    /**
     * Reads what the request presents as the client identity, without a
     * database lookup.
     *
     * For RouteAuth::_presentedIdentities(), which computes the identities once
     * per request. The Basic header wins when present; otherwise the body's
     * client_id. A request that presents no id has no identity, so nothing is
     * checked or counted for it.
     *
     * @param array $request The request, as parse() takes it.
     *
     * @return string 'oauth:<client_id>', or '' when no id is presented.
     */
    public static function identity(array $request)
    {
        $parsed = self::_parse($request);
        $id = (string)($parsed['basic'][0] ?? $parsed['params']['client_id'] ?? '');
        return '' === $id ? '' : 'oauth:' . $id;
    }

    /**
     * Answers one token request and ends the response.
     *
     * @param array  $request  The request: authorization (the Authorization
     *                         header, or a Basic header rebuilt from
     *                         PHP_AUTH_USER), contentType, query (the raw
     *                         query string) and body (the raw body).
     * @param string $identity The identity the router computed for this
     *                         request, from RouteAuth::_failIdentity('oauth').
     *                         It is what the failed-credential limit reads
     *                         and counts, so one value serves both.
     *
     * @return void
     */
    public static function handle(array $request, $identity)
    {
        $identity = (string)$identity;
        $parsed = self::_parse($request);

        // Request format first. None of these counts against the client.
        if (null !== $parsed['error']) {
            self::_fail('invalid_request', $parsed['error'], null);
        }
        $params = $parsed['params'];
        $basic = $parsed['basic'];
        // Two methods at once is a body client_secret, or a body client_id
        // that names a different client than the header does. A body
        // client_id equal to the Basic id is what several client libraries
        // send, and says nothing the header does not (RFC 6749 section 2.3).
        // An empty parameter was dropped by _parse(), so it is not "sent".
        if (null !== $basic
            && (isset($params['client_secret'])
                || (isset($params['client_id'])
                    && $params['client_id'] !== (string)$basic[0]))
        ) {
            self::_fail(
                'invalid_request',
                _('Send the client credentials one way: an Authorization header or the request body, not both.'),
                null
            );
        }
        if (!isset($params['grant_type'])) {
            self::_fail('invalid_request', _('The grant_type parameter is required.'), null);
        }
        if ('client_credentials' !== $params['grant_type']) {
            self::_fail(
                'unsupported_grant_type',
                _('Only the client_credentials grant is supported.'),
                null
            );
        }

        // Which credentials, and how they were sent.
        if (null !== $basic) {
            $clientID = (string)$basic[0];
            $secret = (string)$basic[1];
        } else {
            $clientID = (string)($params['client_id'] ?? '');
            // Read from the parsed raw body, never $_POST (the boot trims
            // it) and never filter_input (PHP's name mangling would let
            // client.secret reach a different check than client_secret):
            // a secret is compared byte for byte, and every name check in
            // _parse() uses the same mangled names as this read.
            $secret = (string)($params['client_secret'] ?? '');
        }
        $viaBasic = $parsed['basicHeader'];

        // D7: refuse a source that used up its failures BEFORE the credential
        // test. It only ever answers 429; it never skips authenticate(). The
        // refusal is audited first (U1), with the client id when that id
        // names a client.
        if ('' !== $identity) {
            RateLimit::refuseBlockedSource(
                User::requestAddress(),
                [$identity],
                static function () use ($clientID) {
                    self::_auditRateLimited($clientID);
                }
            );
        }

        $client = OAuthClient::authenticate($clientID, $secret);
        if (null === $client) {
            self::_refuseClient($identity, $viaBasic, null);
        }
        $user = new User((int)$client->get('userID'));
        // A disabled user's client is refused as a wrong secret is (#3158
        // U5a). Only the audit row's text says why.
        if ($user->isDisabled()) {
            self::_refuseClient($identity, $viaBasic, $client, User::DISABLED_REASON);
        }
        // D7: the role's allowed-networks check never runs on an
        // unauthenticated route, so it runs here for the bound user. A
        // refusal is the same invalid_client.
        if (!$user->networkAllows(User::requestAddress())) {
            self::_refuseClient($identity, $viaBasic, $client);
        }

        // D3 issue rules: a subset of the client's scopes, checked again
        // against the bound user only.
        $clientScopes = $client->scopes();
        $requested = self::_scopeList($params['scope'] ?? null);
        if (null === $requested) {
            $requested = $clientScopes;
        } else {
            foreach ($requested as $scope) {
                if (!Authorization::covers($clientScopes, $scope)) {
                    self::_fail(
                        'invalid_scope',
                        _('The scope is outside what this client may request.'),
                        $client
                    );
                }
            }
        }
        $userPerms = Authorization::ownerPermissions((int)$user->get('id'));
        $granted = [];
        foreach ($requested as $scope) {
            if (Authorization::covers($userPerms, $scope)) {
                $granted[] = $scope;
            }
        }
        $granted = APIToken::normalizeScopes($granted);
        if ([] === $granted) {
            self::_fail(
                'invalid_scope',
                _('None of the requested scopes may be granted.'),
                $client
            );
        }

        // D5: the lifetime is the setting, cut to FOG_API_TOKEN_MAX_DAYS.
        $limit = APIToken::expiryLimit();
        if (APIToken::LIMIT_UNREAD === $limit) {
            self::_failServer($client, 'FOG_API_TOKEN_MAX_DAYS could not be read.');
        }
        $now = strtotime(self::storageNow());
        $ttl = self::lifetime(OAuthClient::tokenTTL(), $limit, $now);
        // A token with less than OAuthClient::MIN_TTL left under
        // FOG_API_TOKEN_MAX_DAYS is not worth issuing.
        if ($ttl < OAuthClient::MIN_TTL) {
            self::_fail(
                'invalid_request',
                _('The server limits how long an API token may live, so none can be issued.'),
                $client
            );
        }
        $expires = date('Y-m-d H:i:s', $now + $ttl);

        // D5: the live-token cap and the insert, serialized per client by a
        // lock on the client row so two requests cannot both take the last
        // slot.
        $result = self::_issue($client, $granted, $expires, $now);
        if (null === $result) {
            // A rotate or a disable committed after authenticate() read the
            // client: the secret that was presented is no longer valid.
            self::_refuseClient($identity, $viaBasic, $client);
        }
        if (is_int($result)) {
            self::_audit(
                Audit::OAUTH_TOKEN_REFUSED,
                Audit::DENIED,
                $client,
                'error=token_cap'
            );
            Route::refuse(
                HTTPResponseCodes::HTTP_TOO_MANY_REQUESTS,
                'rate_limit.exceeded',
                _('This client holds too many live tokens. Retry after the time in the Retry-After header.'),
                ['Retry-After: ' . max(1, $result), 'Cache-Control: no-store']
            );
        }
        if (!is_string($result)) {
            self::_failServer($client, 'The token was not stored.');
        }
        self::_cleanup($now);
        try {
            $client->touch();
        } catch (\Throwable $e) {
            self::logFault('OAuth client last-used was not written: ' . $e->getMessage());
        }
        self::_audit(
            Audit::OAUTH_TOKEN_ISSUED,
            Audit::ALLOWED,
            $client,
            'scope=' . implode(' ', $granted) . ' expires_in=' . $ttl
        );
        header('Cache-Control: no-store');
        header('Pragma: no-cache');
        HTTPResponseCodes::breakHead(
            HTTPResponseCodes::HTTP_SUCCESS,
            json_encode(
                [
                    'access_token' => $result,
                    'token_type' => 'Bearer',
                    'expires_in' => $ttl,
                    'scope' => implode(' ', $granted)
                ],
                JSON_UNESCAPED_SLASHES
            ),
            'application/json'
        );
    }

    /**
     * The lifetime a token gets (ADR 0054 D5): the setting, cut so the token
     * does not outlive FOG_API_TOKEN_MAX_DAYS.
     *
     * FOG_API_TOKEN_MAX_DAYS is a last day (APIToken::expiryLimit()), not
     * seconds, so the lifetime is min(setting, limit - now). A result under
     * OAuthClient::MIN_TTL is refused by the caller.
     *
     * @param int         $ttl   The lifetime in seconds, from tokenTTL().
     * @param string|null $limit The storage-zone last moment, or null.
     * @param int         $now   The storage-zone time, as a timestamp.
     *
     * @return int Seconds. Zero or negative when the limit has passed.
     */
    public static function lifetime($ttl, $limit, $now)
    {
        $ttl = (int)$ttl;
        if (null !== $limit) {
            $ttl = min($ttl, strtotime((string)$limit) - (int)$now);
        }
        return $ttl;
    }

    /**
     * Parses the request.
     *
     * Never answers. The first format fault is returned in 'error' and
     * handle() answers it; identity() ignores it.
     *
     * @param array $request As handle().
     *
     * @return array error (string|null), params (name => value), basic
     *               ([id, secret] decoded per RFC 6749 section 2.3.1, or
     *               null), basicHeader (whether an Authorization: Basic
     *               header was sent at all).
     */
    private static function _parse(array $request)
    {
        $out = [
            'error' => null,
            'params' => [],
            'basic' => null,
            'basicHeader' => false
        ];
        // Credentials in the query string are refused: the web server logs
        // query strings.
        // Names are compared as PHP names them (_pairs()), so client.secret
        // and "client secret" are the parameter client_secret.
        foreach (self::_pairs((string)($request['query'] ?? '')) as $pair) {
            [$name] = $pair;
            if (in_array($name, ['client_id', 'client_secret'], true)) {
                $out['error'] = _('Client credentials must not be sent in the query string.');
                return $out;
            }
        }
        $header = trim((string)($request['authorization'] ?? ''));
        if (0 === stripos($header, 'basic ')) {
            $out['basicHeader'] = true;
            // The id and the secret are form-urlencoded before the base64
            // (section 2.3.1), so they are decoded after it. Split on the
            // first colon only.
            $decoded = base64_decode(trim(substr($header, 6)), true);
            if (false !== $decoded && false !== strpos($decoded, ':')) {
                $parts = explode(':', $decoded, 2);
                $out['basic'] = [urldecode($parts[0]), urldecode($parts[1])];
            } else {
                // A Basic header that does not decode is a presented
                // credential that fails, not an absent one.
                $out['basic'] = ['', ''];
            }
        }
        $type = strtolower(trim((string)strtok((string)($request['contentType'] ?? ''), ';')));
        if (self::FORM !== $type) {
            $out['error'] = _('The request body must be application/x-www-form-urlencoded.');
            return $out;
        }
        $body = (string)($request['body'] ?? '');
        if (strlen($body) > self::MAX_BODY) {
            $out['error'] = _('The request body is too large.');
            return $out;
        }
        foreach (self::_pairs($body) as $pair) {
            // RFC 6749 section 3.2: a parameter sent without a value is
            // treated as if it was omitted. Dropped before the duplicate
            // check, so an empty copy is neither a duplicate nor "sent".
            [$name, $value, $isArray] = $pair;
            if ('' === $value) {
                continue;
            }
            if ($isArray) {
                // "a[]" or "a[x]": PHP makes it an array, and every
                // parameter of this endpoint is a single value.
                $out['error'] = _('A parameter must be a single value.');
                return $out;
            }
            if (array_key_exists($name, $out['params'])) {
                // A parameter given twice (section 3.2).
                $out['error'] = _('A parameter was sent more than once.');
                return $out;
            }
            $out['params'][$name] = $value;
        }
        return $out;
    }

    /**
     * Splits a form-urlencoded string into decoded [name, value, isArray]
     * triples; isArray is true for an "a[]" or "a[x]" name.
     *
     * The name gets PHP's own mangling, a "." or a space becoming "_", so
     * every name check here sees the name PHP would give the parameter.
     * Otherwise client.secret would pass a check on client_secret and still
     * be the parameter PHP's superglobals call client_secret.
     *
     * @param string $raw The raw string.
     *
     * @return array
     */
    private static function _pairs($raw)
    {
        $pairs = [];
        foreach (explode('&', $raw) as $part) {
            if ('' === $part) {
                continue;
            }
            $bits = explode('=', $part, 2);
            // PHP cuts a name at a NUL, drops leading spaces, turns "." and
            // " " into "_", turns a "[" with no later "]" into "_", and
            // reads "a[]" or "a[x]" as the parameter "a" (an array).
            $name = urldecode($bits[0]);
            $nul = strpos($name, "\0");
            if (false !== $nul) {
                $name = substr($name, 0, $nul);
            }
            $name = str_replace(['.', ' '], '_', ltrim($name, ' '));
            $open = strpos($name, '[');
            $isArray = false;
            if (false !== $open) {
                if (false === strpos($name, ']', $open)) {
                    $name[$open] = '_';
                } else {
                    $name = substr($name, 0, $open);
                    $isArray = true;
                }
            }
            $pairs[] = [$name, urldecode($bits[1] ?? ''), $isArray];
        }
        return $pairs;
    }

    /**
     * A space-separated scope parameter as a list.
     *
     * @param string|null $scope The parameter, null when absent.
     *
     * @return array|null Null when no scope was named, so the token gets all
     *                    of the client's scopes. A scope parameter that names
     *                    nothing is an empty list, which grants nothing.
     */
    private static function _scopeList($scope)
    {
        if (null === $scope) {
            return null;
        }
        $list = [];
        foreach (explode(' ', (string)$scope) as $one) {
            $one = strtolower(trim($one));
            if ('' !== $one) {
                $list[] = $one;
            }
        }
        return array_values(array_unique($list));
    }

    /**
     * Refuses a client: counts the failure, audits it, answers invalid_client.
     *
     * @param string           $identity The presented identity, '' for none.
     * @param bool             $viaBasic Whether an Authorization: Basic
     *                                   header was used.
     * @param OAuthClient|null $client   The client when the secret was right
     *                                   but the network refused, or its
     *                                   user is disabled.
     * @param string           $note     More audit text, '' for none. The
     *                                   answer does not change.
     *
     * @return void
     */
    private static function _refuseClient($identity, $viaBasic, $client, $note = '')
    {
        RateLimit::authFailed($identity);
        self::_fail(
            self::INVALID_CLIENT,
            _('Client authentication failed.'),
            $client,
            $viaBasic,
            $note
        );
    }

    /**
     * Audits and answers an RFC 6749 error, then ends the response.
     *
     * invalid_client answers 401 with WWW-Authenticate: Basic realm="fog"
     * only when the client used an Authorization: Basic header. Every other
     * case answers 400 (section 5.2).
     *
     * @param string           $code     The RFC error code.
     * @param string           $text     error_description.
     * @param OAuthClient|null $client   The client, when the request got that far.
     * @param bool             $viaBasic Whether an Authorization: Basic
     *                                   header was used.
     * @param string           $note     More audit text, '' for none.
     *
     * @return void
     */
    private static function _fail($code, $text, $client, $viaBasic = false, $note = '')
    {
        self::_audit(
            Audit::OAUTH_TOKEN_REFUSED,
            Audit::DENIED,
            $client,
            'error=' . $code . ('' !== $note ? ' ' . $note : '')
        );
        $status = HTTPResponseCodes::HTTP_BAD_REQUEST;
        header('Cache-Control: no-store');
        header('Pragma: no-cache');
        if (self::INVALID_CLIENT === $code && $viaBasic) {
            $status = HTTPResponseCodes::HTTP_UNAUTHORIZED;
            header('WWW-Authenticate: Basic realm="fog"');
        }
        HTTPResponseCodes::breakHead(
            $status,
            json_encode(
                ['error' => $code, 'error_description' => $text],
                JSON_UNESCAPED_SLASHES
            ),
            'application/json'
        );
    }

    /**
     * Audits and answers a fault of the server, then ends the response.
     *
     * @param OAuthClient $client The client.
     * @param string      $cause  What failed, for the error log only.
     *
     * @return void
     */
    private static function _failServer(OAuthClient $client, $cause)
    {
        Problem::logInternal($cause, 'oauth token');
        self::_audit(
            Audit::OAUTH_TOKEN_REFUSED,
            Audit::FAILED,
            $client,
            'error=server_error'
        );
        header('Cache-Control: no-store');
        Route::sendResponse(
            HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
            Problem::internalBody('server.internal')
        );
    }

    /**
     * Refuses a token request that did not arrive over HTTPS (RFC 6749
     * section 3.2). RFC 6749 section 5.2: 400 invalid_request.
     *
     * Route calls it before it reads any credential, and FOG_API_ALLOW_HTTP
     * does not lift it: the setting governs a Bearer token on the other
     * routes, never the secret exchange. No audit row is written: no client
     * was identified and nothing was presented for judgment. It is not
     * _fail(), which audits.
     *
     * @return void
     */
    public static function refuseInsecure()
    {
        header('Cache-Control: no-store');
        header('Pragma: no-cache');
        HTTPResponseCodes::breakHead(
            HTTPResponseCodes::HTTP_BAD_REQUEST,
            json_encode(
                [
                    'error' => 'invalid_request',
                    'error_description' => _('The token endpoint accepts requests over HTTPS only.')
                ],
                JSON_UNESCAPED_SLASHES
            ),
            'application/json'
        );
    }

    /**
     * Checks the live-token cap and stores one token, under a lock on the
     * client row.
     *
     * @param OAuthClient $client  The client.
     * @param array       $granted The scopes granted.
     * @param string      $expires Storage-zone expiry.
     * @param int         $now     The storage-zone time, as a timestamp.
     *
     * @return string|int|false|null The plaintext token; or the seconds until
     *                               the soonest live token expires when the cap
     *                               is reached; or false when the row did not
     *                               store; or null when the client's secret or
     *                               enabled flag changed since authenticate()
     *                               read it.
     */
    private static function _issue(OAuthClient $client, array $granted, $expires, $now)
    {
        $id = (int)$client->get('id');
        try {
            return self::$DB->transaction(
                static function () use ($client, $granted, $expires, $now, $id) {
                    $locked = self::$DB
                        ->query(
                            'SELECT `ocSecretHash`, `ocEnabled` FROM `oauthClients`'
                            . ' WHERE `ocID` = :id FOR UPDATE',
                            [],
                            [':id' => $id]
                        )
                        ->fetch()
                        ->get();
                    // A rotate or a disable commits under this same row lock
                    // (OAuthClient::rotate(), setEnabled()). One that landed
                    // after authenticate() read the row leaves a different
                    // hash or flag here, so the old secret issues nothing
                    // (ADR 0054 D6: a rotate is immediate).
                    if (!is_array($locked)
                        || !hash_equals(
                            (string)$client->get('secretHash'),
                            (string)($locked['ocSecretHash'] ?? '')
                        )
                        || '1' !== (string)($locked['ocEnabled'] ?? '')
                    ) {
                        return null;
                    }
                    // "Live" is enabled and not expired.
                    $row = self::$DB
                        ->query(
                            'SELECT COUNT(*) AS `cnt`, MIN(`atExpires`) AS `soonest`'
                            . ' FROM `apiTokens` WHERE `atClientID` = :id'
                            . ' AND `atEnabled` = 1 AND `atExpires` > :now',
                            [],
                            [':id' => $id, ':now' => date('Y-m-d H:i:s', $now)]
                        )
                        ->fetch()
                        ->get();
                    if ((int)($row['cnt'] ?? 0) >= self::MAX_LIVE_TOKENS) {
                        return max(1, strtotime((string)$row['soonest']) - $now);
                    }
                    return APIToken::issueForClient($client, $granted, $expires);
                }
            );
        } catch (\Throwable $e) {
            self::logFault('OAuth token was not issued: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Deletes client tokens that expired more than a day ago (D5).
     *
     * Best effort, in the storage zone, oldest first and a bounded batch. A
     * failure never fails the issue. A minted token is never touched: only a
     * row with atClientID set, and an expired one.
     *
     * @param int $now The storage-zone time, as a timestamp.
     *
     * @return void
     */
    private static function _cleanup($now)
    {
        try {
            self::$DB->query(
                'DELETE FROM `apiTokens` WHERE `atClientID` IS NOT NULL'
                . ' AND `atExpires` < :cut ORDER BY `atExpires` LIMIT '
                . (int)self::CLEANUP_LIMIT,
                [],
                [':cut' => date('Y-m-d H:i:s', $now - self::CLEANUP_AFTER)]
            );
        } catch (\Throwable $e) {
            self::logFault('OAuth token cleanup failed: ' . $e->getMessage());
        }
    }

    /**
     * Audits a request the failed-credential limit refused (U1).
     *
     * The limit answers before authenticate(), so the client is looked up
     * here by the presented id alone. The row names the client only when the
     * id matches one exactly, as for every other row (see _audit()). A fault
     * here never changes the 429.
     *
     * @param string $clientID The presented client id, '' for none.
     *
     * @return void
     */
    private static function _auditRateLimited($clientID)
    {
        $named = null;
        try {
            if ('' !== $clientID) {
                $row = (new OAuthClient())
                    ->set('clientID', $clientID)
                    ->load('clientID');
                if ($row->isValid()
                    && hash_equals((string)$row->get('clientID'), $clientID)
                ) {
                    $named = $row;
                }
            }
        } catch (\Throwable $e) {
            self::logFault('OAuth client was not read for the 429 audit row: ' . $e->getMessage());
        }
        self::_audit(
            Audit::OAUTH_TOKEN_REFUSED,
            Audit::DENIED,
            $named,
            'error=rate_limit.auth_failures'
        );
    }

    /**
     * Writes the audit row of one token request.
     *
     * One per request, except a refusal: that is one per address, client,
     * reason and minute (RateLimit::auditSlot()). The secret is never
     * recorded. The client id is a public value and is recorded only for a
     * client that exists: a presented id that matches no client is a
     * credential somebody typed, and is not written down (the rule
     * RouteAuth::_testBearer() states for a bad token).
     *
     * @param string           $type    An Audit OAUTH_TOKEN_* constant.
     * @param string           $outcome An Audit outcome.
     * @param OAuthClient|null $client  The client, when the request got that far.
     * @param string           $text    The result, e.g. error=invalid_scope.
     *
     * @return void
     */
    private static function _audit($type, $outcome, $client, $text)
    {
        // D7: a refusal row is written once per address, client, reason and
        // minute, counted through the rate-limit store. A later window's row
        // carries the count of the requests it did not write.
        if (Audit::OAUTH_TOKEN_REFUSED === $type) {
            $suppressed = RateLimit::auditSlot(
                User::requestAddress(),
                $text,
                null === $client ? 0 : (int)$client->get('id')
            );
            if (null === $suppressed) {
                return;
            }
            if ($suppressed > 0) {
                $text .= ' suppressed=' . $suppressed;
            }
        }
        $row = [
            'type' => $type,
            'outcome' => $outcome,
            'subjectType' => 'oauthclient',
            'authSource' => 'oauth',
            'text' => $text,
            'renderable' => 1
        ];
        if (null !== $client) {
            $row['subjectID'] = (int)$client->get('id');
            $row['subjectLabel'] = (string)$client->get('clientID');
            $row['text'] = 'client_id=' . (string)$client->get('clientID') . ' ' . $text;
        }
        try {
            Audit::record($row);
        } catch (\Throwable $e) {
            self::logFault('OAuth token audit row was not written: ' . $e->getMessage());
        }
    }
}
