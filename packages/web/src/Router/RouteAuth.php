<?php
/**
 * Auth dispatch: the request gate, every credential check, and the OAuth token endpoint.
 *
 * Split out of Route (ADR 0066). Route keeps the public entry points
 * and the per-request state; this class holds the code.
 *
 * PHP version 7.4+
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

use FOG\Audit\Audit;
use FOG\Auth\CSRF;
use FOG\Auth\TokenScope;
use FOG\Base\FOGBase;
use FOG\Items\APIToken;
use FOG\Items\User;

/**
 * Auth dispatch: the request gate, every credential check, and the OAuth token endpoint.
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class RouteAuth extends FOGBase
{
    /**
     * The api setup is enabled?
     *
     * @var bool
     */
    private static $_enabled = false;
    /**
     * The currently defined token.
     *
     * @var string
     */
    private static $_token = '';
    /**
     * FOG_API_REFUSE_LEGACY_AUTH as read: '1' refuses Basic auth and the
     * fog-api-token / fog-user-token pair (#3216). Anything else accepts
     * them, as every release before it did.
     *
     * @var string
     */
    private static $_refuseLegacy = '0';
    /**
     * The rate limit bucket id of the caller behind the Bearer token of the
     * request: c:<client id> for a token an OAuth client got, u:<user id> for
     * a personal token. '' for any other credential. Set only by
     * _testBearer(), after the token resolved to a user, so a refused token
     * never makes a bucket.
     *
     * @var string
     */
    private static $_bearerPrincipal = '';
    /**
     * The apiTokens row id of the Bearer token that authenticated the
     * request, or 0 for any other credential. Set only by _testBearer(),
     * beside $_bearerPrincipal. The image transfer grant needs it, so the
     * transfer token names the API token that minted it (ADR 0055, D4). It
     * only records the row id: no auth decision reads it here.
     *
     * @var int
     */
    private static $_bearerTokenID = 0;
    /**
     * The credential that signed this request in, by the name its refusal
     * has in the audit log: bearer, user-token or basic. '' for a browser
     * session, and for a route that needs no sign-in. Not api-token: that
     * header signs nobody in without a second credential.
     *
     * For the audit log only (#3803). No access decision may read it.
     *
     * @var string
     */
    private static $_authSource = '';
    /**
     * The identities this request presents, for the failed sign-in limit.
     * Set once in the constructor by _presentedIdentities(), read by the
     * gate and by every failure count.
     *
     * @var array
     */
    private static $_identities = [];
    /**
     * Is this request for the OAuth token endpoint, on either spelling of the
     * path? Set once in the constructor, before _presentedIdentities() reads
     * it. ADR 0054.
     *
     * @var bool
     */
    private static $_oauthTokenPath = false;
    /**
     * The apiTokens row id of the Bearer token that authenticated the
     * request, or 0 for any other credential. Read-only outside this class:
     * only _testBearer() sets it (ADR 0066).
     *
     * @return int
     */
    public static function bearerTokenID()
    {
        return self::$_bearerTokenID;
    }
    /**
     * The checks of a route that only another FOG server calls (ADR 0055):
     * /api/v1, HTTPS, a Bearer token, then the permission by name.
     *
     * @param string   $route   The name of the route, for its 404.
     * @param callable $allowed fn(APIToken): bool. The permission check of the route.
     * @param string   $refusal The text when that check says no.
     *
     * @throws RouteProblem 404, 403 or 401.
     * @return int The apiTokens row id.
     */
    public static function peerToken(string $route, callable $allowed, string $refusal): int
    {
        if (!Problem::$strict) {
            throw new RouteProblem(404, Problem::notFound($route));
        }
        // FOG_API_ALLOW_HTTP does not open these routes.
        if (!HttpsOnly::requestIsHttps($_SERVER, (string)self::getSetting('FOG_API_TRUSTED_PROXIES'))) {
            throw RouteProblem::coded(403, 'auth.tls_required', _('This route needs HTTPS.'));
        }
        $id = self::bearerTokenID();
        if ($id < 1) {
            throw RouteProblem::coded(401, 'auth.bearer_required', _('This route needs a Bearer API token.'), ['WWW-Authenticate: Bearer']);
        }
        if (!$allowed(new APIToken($id))) {
            throw RouteProblem::coded(403, 'auth.forbidden', $refusal);
        }
        return $id;
    }
    /**
     * The value of a query parameter of a peer route that must be a positive
     * whole number.
     *
     * @param mixed  $value   What the request sent, or null.
     * @param int    $default The value when the request does not send it.
     * @param int    $max     The largest value.
     * @param string $refusal The text for any other value.
     *
     * @throws RouteProblem 400
     * @return int
     */
    public static function peerNumber($value, int $default, int $max, string $refusal): int
    {
        if (null === $value) {
            return $default;
        }
        if (!is_string($value) || 1 !== preg_match('/\A[1-9][0-9]{0,9}\z/', $value) || (int)$value > $max) {
            throw RouteProblem::coded(400, 'request.invalid', $refusal);
        }
        return (int)$value;
    }
    /**
     * The name of the credential that signed this request in, or ''. For the
     * audit log only: see $_authSource.
     *
     * @return string
     */
    public static function authSource()
    {
        return self::$_authSource;
    }
    /**
     * Runs the legacy credential checks, the API token then the user token,
     * for a handler that checks again on its own (export()). Each answers 401
     * and exits on a refusal (ADR 0066).
     *
     * @return void
     */
    public static function requireApiCredential()
    {
        self::_testToken();
        self::_testAuth();
    }
    /**
     * The answer while FOG_API_ENABLED is off: a 308 to the management page,
     * and the end of the request. Both switch gates in _openRequest() give it.
     *
     * @return void
     */
    private static function _redirectApiDisabled()
    {
        header(
            sprintf(
                'Location: %s://%s%smanagement/index.php',
                self::$httpproto,
                self::$httphost,
                Route::$_webrootbase
            ),
            true,
            308
        );
        exit;
    }
    /**
     * The user name of the Basic credential on this request, or '' when none
     * was sent. The password stays inside this class (ADR 0066).
     *
     * @return string
     */
    public static function basicAuthUser()
    {
        return self::_basicAuthCredentials()[0];
    }
    /**
     * Opens an API request: the request and trace ids, the problem-document
     * exception handler, the prefix and the webroot, the API switch and the
     * HTTPS rule, and every credential check. It answers and exits on any
     * refusal, so the constructor dispatches only a request that passed.
     *
     * @return void
     */
    public static function _openRequest()
    {
        Route::$apiRequest = true;
        // One PHP process can open more than one request.
        self::$_authSource = '';
        // ADR 0049 rule 6: every API response names its request, so a 5xx
        // support case starts from an id the admin can grep in the log.
        if (!headers_sent()) {
            header('FOG-Request-Id: ' . Problem::requestId());
            // #3216: a valid caller trace id is echoed, never adopted. An
            // invalid one is ignored and the request runs as usual.
            if ('' !== Problem::traceId()) {
                header('FOG-Trace-Id: ' . Problem::traceId());
                if ('x-request-id' === Problem::traceSource()) {
                    header('X-Request-Id: ' . Problem::traceId());
                }
            }
        }
        // ADR 0049 rule 5: an uncaught \Throwable on an API request answers
        // a 500 problem document. Without this, a TypeError becomes a PHP
        // fatal whose body depends on display_errors and can carry the
        // file path and the line.
        set_exception_handler(
            function ($e) {
                Problem::logInternal($e, 'uncaught');
                if (headers_sent()) {
                    return;
                }
                // A getX() wrapper on the stack would re-raise inside this
                // handler. Nothing is left to catch it, so answer instead.
                Route::$_rethrowDepth = 0;
                try {
                    RouteResponse::sendResponse(
                        HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                        Problem::internalBody('server.internal')
                    );
                } catch (\Throwable $second) {
                    // The answer itself failed (the audit write, the hook,
                    // the translation). A handler that throws ends in the
                    // PHP fatal this exists to prevent, so send a fixed
                    // minimal problem straight out, with no audit row.
                    $generic = 'An internal error occurred. Quote the reference in instance to the administrator.';
                    HTTPResponseCodes::breakHead(
                        HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                        json_encode(
                            [
                                'type' => Problem::TYPE_BASE . 'server.internal',
                                'title' => 'Internal error',
                                'status' => HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
                                'detail' => $generic,
                                'instance' => Problem::instance(),
                                'code' => 'server.internal'
                            ] + (ApiVersion::isV2() ? [] : ['error' => $generic]) + ('' !== Problem::traceId() ? ['traceId' => Problem::traceId()] : [])
                        ),
                        Problem::contentType()
                    );
                }
            }
        );
        list(
            self::$_enabled,
            self::$_token,
            $webrootsetting,
            $allowHttp,
            $trustedProxies,
            self::$_refuseLegacy
        ) = self::getSetting(
            [
                'FOG_API_ENABLED',
                'FOG_API_TOKEN',
                'FOG_WEB_ROOT',
                'FOG_API_ALLOW_HTTP',
                'FOG_API_TRUSTED_PROXIES',
                'FOG_API_REFUSE_LEGACY_AUTH'
            ]
        );
        /**
         * GH-529: the paths below were written as literal '/fog/...', so at a
         * custom webroot none of them matched. Anchor them to the configured
         * webroot instead, normalized the same way IpxeBootMenu does since the
         * setting turns up with and without either slash.
         *
         * Every mismatch here fails closed -- a wrong or empty setting makes
         * the prefixes stop matching, so an endpoint reverts to requiring
         * auth. There is no value of FOG_WEB_ROOT that opens anything the
         * literal '/fog/' did not already open.
         */
        $webrootbase = trim((string)$webrootsetting, '/');
        $webrootbase = '/' . ($webrootbase === '' ? '' : $webrootbase . '/');
        Route::$_webrootbase = $webrootbase;

        /**
         * ADR 0050: <webroot>api/v1/<route> is the versioned spelling of
         * <webroot><route>. The logical path is computed ONCE, here, and
         * every path test below reads it: the API switch, the public routes,
         * the agent certificate gate and the agent-route flag. A test that
         * read the raw path would see /fog/api/v1/system/export as a path no
         * list names, and a test that read the raw path for one check and
         * the logical one for another could let a prefix skip a gate.
         */
        $rawPath = (string)strtok((string)self::$requesturi, '?');
        if (ApiVersion::pathIsV2($rawPath, $webrootbase)) {
            // The prefix stays on the path, so none of the path tests below
            // can match a v2 request (ADR 0050).
            Route::$_logicalRequestPath = $rawPath;
            self::_openV2((string)$trustedProxies, (string)$allowHttp);
            return;
        }
        list($apiVersion, $requripath) = RoutePrefixShim::_logicalPath(
            $rawPath,
            $webrootbase
        );
        Route::$_logicalRequestPath = $requripath;
        // ADR 0054: the OAuth token endpoint. An answer from it must never be
        // cached, whatever the status and whichever layer sends it, so the
        // header is set here, before any of them can answer.
        self::$_oauthTokenPath = rtrim($requripath, '/')
            === $webrootbase . 'oauth/token';
        if (self::$_oauthTokenPath) {
            header('Cache-Control: no-store');
            header('Pragma: no-cache');
            // The route exists on /api/v1 only (ADR 0050). The unversioned
            // spelling is a path no route owns. Answered here because the
            // endpoint is the one route that is reachable without a login:
            // an unversioned request would otherwise be asked to sign in
            // first and answer 401 where every other unknown path says 404.
            if (!$apiVersion) {
                RouteResponse::sendResponse(
                    HTTPResponseCodes::HTTP_NOT_FOUND,
                    Problem::notFound('')
                );
            }
        }
        if ($apiVersion) {
            // Versioned requests get the ADR 0049 status rules and
            // application/problem+json.
            Problem::setStrict(true);
            // Only enrollment administration belongs under REST v1. The
            // device protocol never nests here, and token management keeps
            // its existing unversioned paths.
            $relative = (string)substr($requripath, strlen($webrootbase));
            if (0 === strpos($relative, 'agent/')
                && 'agent/enrollments' !== rtrim($relative, '/')
                && 1 !== preg_match('~^agent/enrollment/[0-9]+/(?:approve|deny|allow-again)/?$~D', $relative)
            ) {
                RouteResponse::sendResponse(
                    HTTPResponseCodes::HTTP_NOT_FOUND,
                    Problem::notFound('')
                );
            }
        }
        /**
         * If API is not enabled redirect to home page.
         *
         * Not the agent routes. FOG_API_ENABLED switches off the REST API
         * that people and API tokens use; /agent/v1/ is FOG's client
         * channel, which the setting never governed for the legacy client
         * (service/*.php) either. Caught here, every fog-agent on a server
         * with the API off was sent a 308 to the login page and could never
         * enroll or poll (forum topic 18241). The agent routes keep their
         * own gate below: enroll issues nothing without an approval, and
         * everything else needs a certificate bound to a host.
         *
         * Not a plugin route that declares itself public either. Those are
         * the pages a browser signs in through (OpenID Connect, Kerberos),
         * so the switch must not take the sign-in with it. The exact path
         * only, and not its /api/v1 spelling. A plugin route that needs a
         * login stays behind the switch. The plugins are asked last, so a
         * request with the API on runs none of their code here.
         */
        $isAgentRoute = 0 === strpos(
            $requripath,
            $webrootbase . Route::AGENT_ROUTE_SEGMENT
        );
        // FOS's channel (/fos/v1/), like the agent's: FOG_API_ENABLED and
        // the HTTPS rule are for people and API tokens. FOS reaches the
        // server over whatever web= names, HTTP on an HTTP netboot, as it
        // reaches service/*.php. Each route checks its own credential.
        $isFosRoute = 0 === strpos(
            $requripath,
            $webrootbase . Route::FOS_ROUTE_SEGMENT
        );
        // The emitter keeps the agent body shape for exactly this test, and
        // not for a path that merely contains the segment (ADR 0049 s3).
        Problem::setAgentRoute($isAgentRoute);
        if (!self::$ajax
            && !self::$_enabled
            && !$isAgentRoute
            && !$isFosRoute
            && ($apiVersion || !in_array($requripath, self::_publicPluginPaths(), true))
        ) {
            self::_redirectApiDisabled();
        }
        /**
         * DatabaseManager lets a plugin route through while a schema update is
         * pending, so that a sign-in page works (#3547). Only an exact path
         * that the plugin declares public goes on, and not its /api/v1
         * spelling. The database is not ready for the others.
         */
        if (false !== strpos($requripath, Route::PLUGIN_ROUTE_PREFIX)
            && !self::schemaIsCurrent()
            && ($apiVersion || !in_array($requripath, self::_publicPluginPaths(), true))
        ) {
            // Not sendResponse(): it replaces the text of a 503.
            HTTPResponseCodes::breakHead(
                HTTPResponseCodes::HTTP_SERVICE_UNAVAILABLE,
                json_encode([
                    'status' => 'schema_update_pending',
                    'error' => _('A database update is pending. Try again when it is done.')
                ])
            );
        }
        /**
         * RFC 6749 section 3.2: a token and its secret must not cross the
         * network in clear text. The test reads the connection only, never a
         * credential, and runs before _presentedIdentities(), RateLimit and
         * every credential test below, so a refusal here looks up no token,
         * writes no audit row and counts no failed sign-in. Not the agent
         * routes (their own certificate channel).
         *
         * - v1 oauth/token over plain HTTP: always refused, whatever
         *   FOG_API_ALLOW_HTTP says. The setting is for a Bearer token, not
         *   for the client secret exchange.
         * - any other v1 route over plain HTTP that carries an API
         *   credential (a Bearer token, Basic auth, or a fog-api-token or
         *   fog-user-token header; see _presentsApiCredential()), or a
         *   session cookie (see _presentsSession()): 403
         *   auth.tls_required, unless FOG_API_ALLOW_HTTP is exactly '1'.
         * - an unversioned route over plain HTTP: the same answer as
         *   before, with a Deprecation header and a Link to the docs, sent
         *   here so it is on every response including an error.
         */
        if (!$isAgentRoute
            && !$isFosRoute
            && !HttpsOnly::requestIsHttps($_SERVER, (string)$trustedProxies)
        ) {
            if ($apiVersion) {
                if (self::$_oauthTokenPath) {
                    OAuthToken::refuseInsecure();
                }
                if ((self::_presentsApiCredential() || self::_presentsSession())
                    && '1' !== (string)$allowHttp
                ) {
                    RouteResponse::sendResponse(
                        HTTPResponseCodes::HTTP_FORBIDDEN,
                        json_encode(
                            [
                                'error' => _('An API credential is accepted over HTTPS only.'),
                                'code' => 'auth.tls_required'
                            ]
                        )
                    );
                }
            } elseif (!headers_sent()) {
                // Keep a Deprecation header another layer already set: two
                // would be ambiguous. The Link below is still appended.
                Deprecation::date(Route::PLAIN_HTTP_DEPRECATED_SINCE);
                header(
                    sprintf(
                        'Link: <%s>; rel="deprecation"; type="text/html"',
                        Route::PLAIN_HTTP_DOCS
                    ),
                    false
                );
            }
        }
        /**
         * #3216: the unversioned prefix is deprecated on every scheme, not
         * only over plain HTTP. Each answer carries a Deprecation date (an
         * earlier one set above, for plain HTTP, stands), a Link
         * rel="successor-version" to the same path under /api/v1, and a
         * Link rel="deprecation" to the versioning page. No Sunset: no date
         * is decided. No log line: the web interface calls these routes on
         * every page, and a line per call would bury the ones that matter.
         * Not the agent or FOS channels, which carry their own version.
         */
        if (!$apiVersion && !$isAgentRoute && !$isFosRoute && !headers_sent()) {
            Deprecation::date(Route::UNVERSIONED_DEPRECATED_SINCE);
            // The path as the client sent it, so it is already encoded.
            Deprecation::successor(
                $webrootbase . Route::API_V1_SEGMENT . '/'
                . substr($requripath, strlen($webrootbase))
            );
            header(
                sprintf(
                    'Link: <%s>; rel="deprecation"; type="text/html"',
                    Route::UNVERSIONED_DOCS
                ),
                false
            );
        }
        /**
         * Routes reachable without API auth. The wildcard routes below
         * vary in their trailing segment, so they are matched on their
         * parent path via dirname(). The /system endpoints are matched
         * exactly instead: status/info are public (dashboard polling),
         * but privileged siblings like /system/export must NOT be swept
         * in by a shared parent-path match.
         */
        $unauthprefixes = [
            $webrootbase . 'bandwidth'
        ];
        $unauthexact = [
            $webrootbase . 'system/status',
            $webrootbase . 'system/info',
            // system/openapi and swagger.json are not here: they need a
            // login. The document names this server's installed plugins,
            // its build and its address, which fingerprint the server.
            // fog-agent enrollment. The caller has no certificate yet -- that
            // is what it is asking for -- so it cannot authenticate. The
            // handler issues nothing on its own authority: see
            // FOG\Agent\Enrollment for the three approvals.
            $webrootbase . 'agent/v1/enroll',
            // FOS imaging progress. FOS has no API credential; the handler
            // takes the report token of the host's task (#2549) instead.
            $webrootbase . Route::FOS_ROUTE_SEGMENT . 'task/progress',
            // The text screen of FOS (#4012), with the same token check
            $webrootbase . Route::FOS_ROUTE_SEGMENT . 'task/screen'
        ];
        /**
         * A plugin may declare one of its /ext/ routes reachable without API
         * auth -- an IdP redirecting a browser back to a callback carries no
         * token and no session, so the request must be answerable before
         * either exists. Only an exact literal path can be declared this way
         * (see _validatePluginRoute), matching how the /system endpoints are
         * handled rather than the parent-path rule the wildcard routes use.
         *
         * Being unauthenticated here does NOT mean unguarded: the handler
         * still runs behind whatever it checks for itself, and the route
         * carries no permission, so nothing in FOG's data is reachable
         * through it that the plugin did not deliberately expose.
         */
        $unauthexact = array_merge($unauthexact, self::_publicPluginPaths());
        $requribase = dirname($requripath);
        $isunauth = in_array($requribase, $unauthprefixes)
            || in_array(rtrim($requripath, '/'), $unauthexact);
        // ADR 0054 D1: the token endpoint is public, on /api/v1 only. The
        // unversioned spelling was answered 404 above and never reaches here,
        // so this exact match cannot open /fog/oauth/token.
        if (self::$_oauthTokenPath && $apiVersion) {
            $isunauth = true;
        }
        /**
         * Snapshot auth state BEFORE running the token/basic-auth tests.
         * At this point FOGUser is valid only when the request arrived
         * already-authenticated via the browser session cookie (populated
         * by loadglobals). Token/basic-auth API clients arrive invalid and
         * become valid inside the block below, so they are excluded here.
         * That distinction is what lets us enforce CSRF on session-cookie
         * traffic (the CSRF-able surface) without touching headless clients.
         */
        $sessionAuthed = self::$FOGUser->isValid();
        /**
         * fog-agent past enrollment authenticates with the client
         * certificate the web server verified -- never a token, never a
         * session (design 0001 5.2). Decided HERE, before any route
         * matches, so a handler under the prefix cannot be reached
         * without a bound host whatever it forgets to check. Enroll is
         * the one exception and it is in $unauthexact above.
         */
        if (!$isunauth
            && 0 === strpos($requripath, $webrootbase . Route::AGENT_ROUTE_SEGMENT)
        ) {
            Route::$agentHost = self::_agentPrincipal();
            if (!Route::$agentHost) {
                HTTPResponseCodes::breakHead(
                    HTTPResponseCodes::HTTP_UNAUTHORIZED,
                    json_encode([
                        'status' => 'unauthorized',
                        'reason' => Route::$agentAuthReason,
                        // Kept so an agent built before the reason existed
                        // reads the same message it always did.
                        'error' => 'client certificate required',
                    ])
                );
            }
            // A bound agent is a machine principal. The site boundary
            // answers "which objects may THIS USER see", and this request
            // has no user by design, so without the declaration every
            // scoped read under the prefix -- the host's own task, its
            // group grants -- answers empty on a server with sites
            // configured (Authorization::_hasNoPrincipal). Declared here,
            // AFTER the certificate bound a host, for the reason
            // service/*.php declare it at the top of the file: it is a
            // positive statement about the entry point, never an
            // inference from a missing user, so a route that lost its 401
            // still would not get it. Every handler under the prefix
            // reads through self::$agentHost and nothing else.
            define('FOG_MACHINE_REQUEST', true);
            // Authenticated by certificate: the token and session tests
            // below are for humans and API tokens and would only 401 it.
            $isunauth = true;
        }
        // LoadGlobals signed nobody in, so a session is refused here too.
        if (!$isunauth || self::$_oauthTokenPath) {
            self::_refuseUnreadPlugins();
        }
        /**
         * The first API switch gate lets an AJAX request through, for the web
         * interface and its browser session. The client sets X-Requested-With.
         * So with the API off, a request with no session must not reach a
         * token or password sign-in through it.
         *
         * That gate also lets the whole FOS channel through. A FOS path that
         * checks its own credential is public here and keeps its answer. Any
         * other FOS path with an API credential is refused.
         *
         * A route that needs no sign-in, and a bound agent, test no
         * credential. They keep their answer whatever the request carries.
         * The token endpoint is itself a sign-in, so with no session it is
         * refused whatever the request carries. On other routes a request
         * with no credential keeps its answer. The web interface relies on
         * that when a session ends.
         *
         * The refusal comes before RateLimit and every credential test.
         * Nothing is looked up or counted.
         */
        if (!self::$_enabled
            && !$sessionAuthed
            && (!$isunauth || self::$_oauthTokenPath)
            && (self::$_oauthTokenPath || self::_presentsApiCredential())
        ) {
            self::_redirectApiDisabled();
        }
        /**
         * Rate limits (see RateLimit). Not for /agent/v1/* (certificate
         * machine traffic at fleet scale) and not for a session cookie (a
         * person in the web interface). A route that needs no sign-in counts
         * against the IP. A route that does first checks the failed sign-ins
         * of this IP AND each identity the request presents, and refuses if
         * ANY of them is at the limit (one script with a stale token behind
         * a proxy must not lock out every other caller of that address, and
         * a password guess must not escape its account's bucket by
         * carrying a fresh token), BEFORE any credential is tested. The
         * identities are computed once here and read by every failure
         * count below. Both can only answer 429: they never skip a
         * credential test below.
         */
        self::$_identities = self::_presentedIdentities();
        if (!$sessionAuthed && !$isAgentRoute) {
            if ($isunauth) {
                RateLimit::countAnonymous(User::requestAddress());
            } else {
                RateLimit::refuseBlockedSource(
                    User::requestAddress(),
                    array_values(self::$_identities)
                );
            }
        }
        if (!$sessionAuthed
            && !$isunauth
        ) {
            /**
             * A Bearer token authenticates on its own -- see _testBearer for
             * why it does not additionally need the server-wide token. The
             * legacy schemes apply only when no Bearer credential is offered,
             * so every existing client is unaffected.
             */
            if (!self::_testBearer()) {
                /**
                 * Test our token.
                 */
                self::_testToken();
                /**
                 * Test our authentication.
                 */
                self::_testAuth();
            }
            /**
             * Role network restriction (#2107) for token and basic-auth
             * clients, which have no session and so never reach the check
             * in User::_isLoggedIn(). By here one of the three tests above
             * has bound the acting user or ended the request. REMOTE_ADDR
             * only; see User::requestAddress().
             */
            self::_requireNetwork();
            // The caller is signed in: one request on its own bucket. An
            // OAuth client has its own. A user has one for all its personal
            // tokens, the legacy headers and basic auth.
            if (self::$FOGUser->isValid()) {
                RateLimit::countPrincipal(
                    '' !== self::$_bearerPrincipal
                        ? self::$_bearerPrincipal
                        : 'u:' . (int)self::$FOGUser->get('id')
                );
            }
        }
        /**
         * A valid session cookie authenticates API calls with no token,
         * so state-changing routes reached that way are CSRF-able. The web
         * UI already sends X-CSRF-Token on every same-origin request
         * (bootstrap-csrf.js); headless clients use a token instead of a
         * session cookie and are exempt via $sessionAuthed above.
         */
        if ($sessionAuthed) {
            CSRF::requireForStateChanging();
        }
    }
    /**
     * Refuses a signed-in caller whose role does not allow this network.
     *
     * @return void
     */
    private static function _requireNetwork()
    {
        if (!self::$FOGUser->isValid()
            || self::$FOGUser->networkAllows(User::requestAddress())
        ) {
            return;
        }
        Audit::record(
            [
                'type' => Audit::API_DENIED,
                'outcome' => Audit::DENIED,
                'subjectType' => 'user',
                'subjectID' => (int)self::$FOGUser->get('id'),
                'subjectLabel' => (string)self::$FOGUser->get('name'),
                'createdBy' => (string)self::$FOGUser->get('name'),
                'authSource' => 'network',
                'renderable' => 1
            ]
        );
        RouteResponse::sendResponse(
            HTTPResponseCodes::HTTP_FORBIDDEN,
            json_encode(
                [
                    'error' => self::$FOGUser->networkRefusalText(
                        _('Your role does not allow API access from this network.')
                    ),
                    'code' => 'auth.network_denied'
                ]
            )
        );
    }
    /**
     * Opens a request on /api/v2 and signs its caller in, or answers it.
     *
     * A Bearer token is the only credential (ADR 0050). No path is open, so
     * there is no list of public paths to match.
     *
     * @param string $trustedProxies FOG_API_TRUSTED_PROXIES.
     * @param string $allowHttp      FOG_API_ALLOW_HTTP.
     *
     * @return void
     */
    private static function _openV2($trustedProxies, $allowHttp)
    {
        ApiVersion::setV2(true);
        if (!headers_sent()) {
            header('FOG-API-Stability: ' . ApiVersion::V2_STABILITY);
        }
        // Drop the session identity before the token is read. A valid session
        // would otherwise carry the full rights of its user past a narrow
        // token. session_abort() leaves the stored session as it was.
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_abort();
        }
        self::$FOGUser = new User();
        if (!self::$_enabled) {
            RouteResponse::refuse(
                HTTPResponseCodes::HTTP_SERVICE_UNAVAILABLE,
                'server.unavailable',
                _('The API is turned off on this server.')
            );
        }
        // DatabaseManager lets each path with /ext/ through while a schema
        // update is pending (#3547). No v2 path is a sign-in page.
        if (false !== strpos((string)Route::$_logicalRequestPath, Route::PLUGIN_ROUTE_PREFIX)
            && !self::schemaIsCurrent()
        ) {
            RouteResponse::refuse(
                HTTPResponseCodes::HTTP_SERVICE_UNAVAILABLE,
                'server.unavailable',
                _('A database update is pending. Try again when it is done.')
            );
        }
        if ('1' !== $allowHttp
            && self::_presentsApiCredential()
            && !HttpsOnly::requestIsHttps($_SERVER, $trustedProxies)
        ) {
            RouteResponse::refuse(
                HTTPResponseCodes::HTTP_FORBIDDEN,
                'auth.tls_required',
                _('An API credential is accepted over HTTPS only.')
            );
        }
        self::_refuseUnreadPlugins();
        self::$_identities = self::_presentedIdentities();
        RateLimit::refuseBlockedSource(
            User::requestAddress(),
            array_values(self::$_identities)
        );
        // _testBearer() ends the request on a token that is not valid.
        if (!self::_testBearer() || !self::$FOGUser->isValid()) {
            RouteResponse::refuse(
                HTTPResponseCodes::HTTP_UNAUTHORIZED,
                self::_presentsLegacyCredential()
                    ? 'auth.bearer_required'
                    : 'auth.unauthenticated',
                _('Send an API token as Authorization: Bearer. Version 2 takes no other credential.'),
                ['WWW-Authenticate: Bearer']
            );
        }
        self::_requireNetwork();
        RateLimit::countPrincipal(self::$_bearerPrincipal);
    }
    /**
     * Ends the request when the list of plugins could not be read: the limits
     * that a plugin adds are not there (#3909). Call it before RateLimit and
     * every credential test, so the fault counts no failed sign-in. A 500,
     * which every route documents for a database fault.
     *
     * @return void
     */
    private static function _refuseUnreadPlugins()
    {
        if (!self::$pluginsUnread) {
            return;
        }
        Problem::logInternal('The list of plugins could not be read.', 'plugins');
        Route::sendResponse(
            HTTPResponseCodes::HTTP_INTERNAL_SERVER_ERROR,
            Problem::internalBody('server.database')
        );
    }
    /**
     * The caller behind the Bearer token of the request (see
     * $_bearerPrincipal), or '' for any other credential.
     *
     * @return string
     */
    public static function bearerPrincipal()
    {
        return self::$_bearerPrincipal;
    }
    /**
     * Test token information.
     *
     * @return void
     */
    private static function _testToken()
    {
        // Both legacy callers (the constructor and export()) start here, so
        // the gate cannot be skipped by a route that tests credentials
        // itself.
        self::_legacyCredentialGate();
        $passtoken = self::_headerToken('HTTP_FOG_API_TOKEN');
        // FOG_API_TOKEN holds the token's hash (#3169). apiTokenHash('') is
        // '', so an install with no token compares exactly as before.
        if (hash_equals(
            (string)self::$_token,
            self::apiTokenHash((string)$passtoken)
        )) {
            return;
        }
        // Only when something was actually presented. An absent header is
        // not an attempt, which is the rule _testAuth() already applies to
        // the user token one method below -- this method did not, and it
        // runs FIRST, so every unauthenticated API request wrote a rejection
        // row. On the lab server that was 73 api-token rows against 1
        // user-token row, which is not a difference in traffic: it is this
        // method recording the ordinary case of nobody presenting anything.
        // Rejections matter because they are rare, and burying the real ones
        // under the routine ones is how a log stops being read.
        //
        // Before sendResponse(), which exits. The presented token is NOT
        // recorded -- a rejected credential is still a credential, and
        // #1261/#1262 was exactly this mistake in the SQL fault log.
        if ('' !== $passtoken) {
            Audit::record(
                [
                    'type' => Audit::TOKEN_REJECTED,
                    'outcome' => Audit::DENIED,
                    'subjectType' => 'system',
                    'authSource' => 'api-token',
                    'renderable' => 1
                ]
            );
            // The failure counts against the caller's IP (RateLimit), under
            // the same rule as the audit row: only a credential that was
            // presented. A request with no credential is a 401 but not an
            // attempt, so it must not fill the bucket and lock out the
            // sign-in of a caller that sent nothing wrong. Counting changes
            // nothing about the answer below. The bucket is the address and
            // the api-token identity the gate already read.
            RateLimit::authFailed(self::_failIdentity('api-token'));
        }
        // 401, not 403. Nothing here has authenticated anybody: this method
        // runs before _testAuth() and its failure means the credential was
        // missing or wrong, which is precisely what 401 is for. 403 says
        // "I know who you are and you may not", and answering it to a caller
        // who presented nothing sends whoever is debugging that client
        // looking for a permission they do not have rather than for the
        // credential they did not send.
        //
        // It also made the router disagree with itself. _testBearer() and
        // _testAuth() both answer 401 for a missing or bad credential; this
        // was the one arm that did not, and because it runs first it decided
        // the response for EVERY unauthenticated request -- so an API call
        // with no headers at all came back 403 while a merely wrong Bearer
        // token came back 401.
        //
        // No WWW-Authenticate header here. sendResponse() adds a Bearer one on
        // the versioned prefixes. It must never be Basic: that makes a browser
        // open its own sign-in box, and the management UI reaches these same
        // routes over XHR.
        //
        // ADR 0049: the body names the reason without saying which part of
        // the credential failed, so it is no oracle. A presented token is
        // `auth.token_invalid`; nothing presented is `auth.unauthenticated`.
        RouteResponse::sendResponse(
            HTTPResponseCodes::HTTP_UNAUTHORIZED,
            json_encode(
                '' !== $passtoken
                    ? [
                        'error' => _('The API token is not valid.'),
                        'code' => 'auth.token_invalid'
                    ]
                    : [
                        'error' => _('Authentication is required.'),
                        'code' => 'auth.unauthenticated'
                    ]
            )
        );
    }
    /**
     * Reads a $_SERVER value, preferring filter_input.
     *
     * filter_input(INPUT_SERVER) reads the SAPI's original request table,
     * not the live $_SERVER array. Keys PHP synthesises after startup --
     * PHP_AUTH_USER/PHP_AUTH_PW among them -- can therefore come back null
     * under FPM even though $_SERVER holds them. Falling back to $_SERVER
     * is the only way to see them reliably; the value is treated as
     * untrusted either way (see _basicAuthCredentials).
     *
     * @param string $key The $_SERVER key to read.
     *
     * @return string
     */
    private static function _serverVar($key)
    {
        $val = filter_input(INPUT_SERVER, $key);
        if ($val === null || $val === false) {
            $val = $_SERVER[$key] ?? '';
        }
        return (string)$val;
    }
    /**
     * Resolves HTTP basic auth credentials for the current request.
     *
     * PHP only populates PHP_AUTH_USER/PHP_AUTH_PW when the Authorization
     * header actually reaches it. Under FastCGI it does not arrive on its
     * own: nginx passes only the fastcgi_params whitelist, and Apache's
     * proxy_fcgi strips it unless CGIPassAuth/SetEnvIf puts it back. FOG's
     * installer now emits that config, but every install that predates the
     * fix still has webserver config without it, and those must keep
     * working without a reinstall -- so decode the header ourselves when
     * PHP_AUTH_USER is absent.
     *
     * REDIRECT_HTTP_AUTHORIZATION is checked too: the Apache vhost rewrites
     * /fog/* into /fog/api/index.php, and Apache prefixes REDIRECT_ onto
     * environment variables that survive an internal redirect.
     *
     * This only recovers a credential the client already sent. It is not a
     * second way in: the caller still has to clear passwordValidate() and
     * the uAllowAPI test below.
     *
     * @return array The username and password, empty strings if absent.
     */
    private static function _basicAuthCredentials()
    {
        $user = self::_serverVar('PHP_AUTH_USER');
        if ($user !== '') {
            return [$user, self::_serverVar('PHP_AUTH_PW')];
        }
        $keys = [
            'HTTP_AUTHORIZATION',
            'REDIRECT_HTTP_AUTHORIZATION'
        ];
        foreach ($keys as $key) {
            $header = trim(self::_serverVar($key));
            if (stripos($header, 'basic ') !== 0) {
                continue;
            }
            // strict base64 decode: a malformed header is not a credential.
            $decoded = base64_decode(substr($header, 6), true);
            if ($decoded === false || strpos($decoded, ':') === false) {
                continue;
            }
            // Split on the first colon only -- colons are legal in a
            // password, but not in a username.
            return explode(':', $decoded, 2);
        }
        return ['', ''];
    }
    /**
     * Reads an RFC 6750 Bearer credential from the Authorization header.
     *
     * The value is an APIToken -- a `fog_`-prefixed string shown once at
     * creation -- sent EXACTLY as issued, with no encoding applied.
     *
     * It is deliberately not base64, and this is the one place the two token
     * systems visibly differ. users.uAPIToken is base64 in its header
     * because the UI displays it that way and always has. An APIToken is
     * displayed once, by us, so the string the user copies can simply be the
     * string the server wants -- there is nothing to encode and nothing to
     * get wrong. Since Bearer accepts only APITokens (ADR 0027), no
     * ambiguity arises from the two spellings.
     *
     * REDIRECT_HTTP_AUTHORIZATION is read for the reason _basicAuthCredentials
     * explains -- under FastCGI the Authorization header does not arrive on
     * its own, and Apache prefixes REDIRECT_ onto what survives the vhost's
     * internal rewrite. That plumbing is why Bearer needs no new webserver
     * config: it rides the header basic auth already had to recover by hand.
     *
     * Public because service/content.php (ADR 0046) reads its own token with
     * the same parse: the scheme is case-insensitive (RFC 7235).
     *
     * @return string|null The decoded token, or null when no Bearer
     *                     credential was presented at all. An empty string
     *                     means the Bearer scheme was named with no token:
     *                     the scheme still decides the request (a 401, no
     *                     fall-through to the other schemes), but nothing is
     *                     audited or counted.
     */
    public static function bearerCredential()
    {
        $keys = [
            'HTTP_AUTHORIZATION',
            'REDIRECT_HTTP_AUTHORIZATION'
        ];
        foreach ($keys as $key) {
            $header = trim(self::_serverVar($key));
            if (stripos($header, 'bearer') !== 0) {
                continue;
            }
            $rest = substr($header, 6);
            // The scheme must be followed by whitespace or by nothing at all.
            // 'Bearertoken' is not a Bearer credential and must fall through
            // to the other schemes; a bare 'Bearer' with no value IS one --
            // it is what a client that built the header from an unset config
            // value sends, and answering 401 tells them that, where falling
            // through answers 403 about a server token they never heard of.
            if ('' !== $rest && !preg_match('/^\s/', $rest)) {
                continue;
            }
            // Returned as sent. An empty value is still an ATTEMPT -- ''
            // rather than null -- so the caller refuses it instead of
            // falling through to another scheme.
            return trim($rest);
        }
        return null;
    }
    /**
     * Whether the request carries an API credential of any type.
     *
     * The plain-HTTP gate on /api/v1 reads this, so one test covers every
     * credential the router accepts: a Bearer token (a bare `Bearer` too,
     * as bearerCredential() counts it), Basic auth, and either legacy
     * header. It reads the headers as sent, not decoded: a value that does
     * not decode still crossed the network in clear text. A blank header is
     * not a credential. It never reads the database, so a refusal still
     * looks up nothing. A session cookie is _presentsSession()'s.
     *
     * @return bool
     */
    private static function _presentsApiCredential()
    {
        return null !== self::bearerCredential()
            || self::_presentsLegacyCredential();
    }
    /**
     * Whether the request carries Basic auth or either legacy token header.
     *
     * The same reading as _presentsApiCredential() without the Bearer test:
     * the headers as sent, never decoded, never the database. A blank header
     * is not a credential.
     *
     * @return bool
     */
    private static function _presentsLegacyCredential()
    {
        foreach (['HTTP_FOG_API_TOKEN', 'HTTP_FOG_USER_TOKEN', 'PHP_AUTH_USER', 'PHP_AUTH_PW'] as $key) {
            if ('' !== trim(self::_serverVar($key))) {
                return true;
            }
        }
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
            if (1 === preg_match('/^basic(\s|$)/i', trim(self::_serverVar($key)))) {
                return true;
            }
        }

        return false;
    }
    /**
     * Signals, and on request refuses, Basic auth and the legacy token pair.
     *
     * Both are deprecated (#3216): Basic auth sends the account password on
     * every call, and fog-user-token is stored in plain text (ADR 0027). A
     * request that presents either gets the RFC 9745 Deprecation header and
     * a Link to the page that names the replacement, whether or not the
     * credential then works. With FOG_API_REFUSE_LEGACY_AUTH exactly '1' it
     * answers 401 auth.legacy_refused instead, on both prefixes: a switch
     * that left the unversioned spelling open would not turn anything off.
     *
     * The refusal tests nothing: no token lookup, no password check, no
     * audit row and no failed sign-in count. It never says whether the
     * credential was right, so it is no oracle, and the RFC 9745 log line in
     * Deprecation::signal() is the record of who still uses it.
     *
     * @return void
     */
    private static function _legacyCredentialGate()
    {
        if (!self::_presentsLegacyCredential()) {
            return;
        }
        Deprecation::signal(
            'Basic auth or the fog-api-token/fog-user-token headers',
            Route::LEGACY_AUTH_DEPRECATED_SINCE,
            null,
            Route::LEGACY_AUTH_DOCS
        );
        if ('1' !== trim((string)self::$_refuseLegacy)) {
            return;
        }
        RouteResponse::refuse(
            HTTPResponseCodes::HTTP_UNAUTHORIZED,
            'auth.legacy_refused',
            _('This server refuses Basic auth and the fog-api-token and fog-user-token headers. Send a fog_ API token as Authorization: Bearer, or use an OAuth client (oauth/token).')
        );
    }
    /**
     * Whether the request carries a PHP session cookie.
     *
     * The plain-HTTP gate on /api/v1 reads this. It reads the cookie name
     * only and never loads the session, so a refusal starts no session and
     * writes no audit row. An empty cookie is not a session, as init.php
     * counts it.
     *
     * @return bool
     */
    private static function _presentsSession()
    {
        return '' !== (string)($_COOKIE[session_name()] ?? '');
    }
    /**
     * A legacy token header, base64-decoded and trimmed.
     *
     * The one reader of fog-api-token and fog-user-token, so the credential
     * tests and the failed sign-in identity decode the same bytes.
     *
     * @param string $server The $_SERVER key, e.g. HTTP_FOG_API_TOKEN.
     *
     * @return string '' when the header is absent.
     */
    private static function _headerToken($server)
    {
        return trim(
            base64_decode((string)filter_input(INPUT_SERVER, $server))
        );
    }
    /**
     * The identities a request presents, for the failed sign-in limit.
     *
     * Read from the request headers alone, with no database lookup, and
     * computed ONCE per request (the constructor stores the result in
     * $_identities), so the gate and every failure count read the same
     * values and cannot disagree. A Bearer token decides the request alone
     * (_testBearer does not test the legacy schemes), so it is the only
     * identity when present. Otherwise each legacy credential that is
     * present is an identity of its own, keyed `api-token`, `user-token`
     * and `basic`: a request can carry all three, and each one that fails is
     * counted in its own bucket (see _failIdentity).
     *
     * Passwords are capped per address and account name: the `basic` bucket
     * is the same for every request that names that account, whatever other
     * headers it carries. Tokens are NOT capped per guess, since each guess
     * is its own bucket. That is accepted: a Bearer token and a user token
     * are 512-bit random values (createSecToken), so guessing one is
     * impractical, and fog-api-token is one server-wide value that
     * authenticates nobody alone (it must pair with a user token or a
     * basic-auth password, and those are capped or unguessable).
     *
     * The basic name is normalized by RateLimit::nameIdentity(), which the
     * web sign-in form uses too.
     * RateLimit stores only a hash of each value.
     *
     * @return array The identity of each presented credential, keyed
     *               `bearer`, or `api-token`, `user-token` and `basic`;
     *               or `oauth` alone on the token endpoint.
     *               Empty when nothing was presented.
     */
    private static function _presentedIdentities()
    {
        // ADR 0054 D7: the token endpoint's own identity kind, `oauth`:
        // the client id the request presents, from the Basic header or the
        // body. It is the only identity there, because the endpoint reads no
        // other credential, and OAuthToken::handle() is what reads it (this
        // route is unauthenticated, so the gate below never does).
        if (self::$_oauthTokenPath) {
            $identity = OAuthToken::identity(self::_oauthTokenRequest());
            return '' === $identity ? [] : ['oauth' => $identity];
        }
        $bearer = self::bearerCredential();
        if (null !== $bearer && '' !== $bearer) {
            return ['bearer' => 'bearer:' . $bearer];
        }
        $out = [];
        $apitoken = self::_headerToken('HTTP_FOG_API_TOKEN');
        if ('' !== $apitoken) {
            $out['api-token'] = 'api-token:' . $apitoken;
        }
        $usertoken = self::_headerToken('HTTP_FOG_USER_TOKEN');
        if ('' !== $usertoken) {
            $out['user-token'] = 'user-token:' . $usertoken;
        }
        list($authUser, $authPass) = self::_basicAuthCredentials();
        // A password with no user name is still an attempt (_testAuth counts
        // it), so it is the identity `basic:` with an empty name.
        if ('' !== $authUser || '' !== $authPass) {
            $out['basic'] = RateLimit::nameIdentity($authUser);
        }

        return $out;
    }
    /**
     * The identity to count a failure against, from the one computed for
     * this request. '' (nothing is counted) when that credential was not
     * presented.
     *
     * @param string $kind bearer, api-token, user-token, basic or oauth.
     *
     * @return string
     */
    private static function _failIdentity($kind)
    {
        return self::$_identities[$kind] ?? '';
    }
    /**
     * Test Bearer authentication.
     *
     * The ONLY credential accepted here is an APIToken (ADR 0027): a 512-bit
     * CSPRNG secret, stored hashed, shown once, individually revocable. It
     * stands on its own, so a Bearer request does NOT additionally need the
     * server-wide fog-api-token. HTTP basic auth still does: its credential
     * is a human-chosen password, and that server-wide gate is the only
     * thing keeping every FOG password from being a standalone API
     * credential. The asymmetry is deliberate, and it is also forced -- one
     * Authorization header carries one credential, so the legacy two-header
     * pair has no Bearer spelling.
     *
     * users.uAPIToken is NOT accepted here, in any encoding. #1324 shipped
     * an interim shape that did accept it; that is withdrawn deliberately
     * rather than by oversight. It stays plaintext in the database and
     * visible in the UI, which is exactly what a Bearer credential must not
     * be -- so the two are separate credentials with separate properties,
     * not two spellings of one. uAPIToken keeps working unchanged as
     * fog-user-token beside fog-api-token, so nothing has to migrate.
     *
     * Once a Bearer credential is PRESENTED it decides the request. Falling
     * through to the other schemes would let a bad Bearer plus good legacy
     * headers still authenticate, which no real client does and which makes
     * a failure impossible to reason about from the status code.
     *
     * @return bool Whether the request authenticated. False means no Bearer
     *              credential was offered -- a presented one that failed
     *              does not return at all.
     */
    private static function _testBearer()
    {
        $token = self::bearerCredential();
        if (null === $token) {
            return false;
        }
        $reason = null;
        $row = APIToken::lookup($token, $reason);
        if (null !== $row) {
            // Bind the token's owner as the acting user so role-based
            // authorization applies, exactly as the fog-user-token path does.
            $user = new User((int)$row->get('userID'));
            self::$FOGUser = $user;
            // ADR 0052: the token's scope list narrows the owner's
            // permissions for this request. NULL narrows nothing.
            // ADR 0054 D3: a token an OAuth client issued carries the flag
            // that Authorization::can() reads to refuse the credential-
            // management nodes. Set here from the row, per request.
            TokenScope::bind(
                (int)$user->get('id'),
                $row->scopes(),
                (int)$row->get('clientID') > 0
            );
            // The caller, not the token: a client holds up to
            // OAuthToken::MAX_LIVE_TOKENS of them.
            self::$_bearerPrincipal = (int)$row->get('clientID') > 0
                ? 'c:' . (int)$row->get('clientID')
                : 'u:' . (int)$row->get('userID');
            self::$_bearerTokenID = (int)$row->get('id');
            self::$_authSource = 'bearer';
            return true;
        }
        // Presented and refused. Recorded for the same reason the
        // fog-user-token rejection is, and the presented token is NOT
        // written down -- a rejected credential is still a credential,
        // which is the mistake #1261/#1262 fixed in the SQL fault log.
        //
        // No subject: a refused token resolved to no owner, by definition of
        // having been refused. Naming the account whose DISABLED token was
        // tried would be useful, but it would mean a second lookup path that
        // reports why a credential failed, and that is an oracle. "A bearer
        // token was refused" is the honest fact.
        //
        // A bare "Bearer" header carries no token. It is not a presented
        // credential, so it writes no audit row and never counts toward the
        // failed sign-in limit -- the rule _testToken() applies to an absent
        // header. Auditing it would let one IP add audit rows without limit,
        // because nothing counts it toward the 429.
        //
        // A token whose owner is disabled says so in the row's text, and
        // nowhere else: the answer below is the one an unknown token gets
        // (#3158 U5a).
        if ('' !== $token) {
            Audit::record(
                [
                    'type' => Audit::TOKEN_REJECTED,
                    'outcome' => Audit::DENIED,
                    'subjectType' => 'user',
                    'authSource' => 'bearer',
                    'text' => 'disabled' === $reason ? User::DISABLED_REASON : '',
                    'renderable' => 1
                ]
            );
            RateLimit::authFailed(self::_failIdentity('bearer'));
        }
        if ('expired' === $reason) {
            // Same audit row and failure count as any refused token. Only
            // the answer differs: a client can tell "renew it" from "wrong".
            RouteResponse::refuse(
                HTTPResponseCodes::HTTP_UNAUTHORIZED,
                'auth.token_expired',
                _('The bearer token expired.'),
                [
                    'WWW-Authenticate: Bearer error="invalid_token", '
                    . 'error_description="The access token expired"'
                ]
            );
        }
        // RFC 6750 section 3.1. A bare "Bearer" header presented no token, so
        // sendResponse() sends the challenge with no error. The unversioned
        // routes are frozen.
        if ('' !== $token && ApiVersion::typed() && !headers_sent()) {
            header(
                'WWW-Authenticate: Bearer error="invalid_token", '
                . 'error_description="The access token is not valid"'
            );
        }
        RouteResponse::sendResponse(
            HTTPResponseCodes::HTTP_UNAUTHORIZED,
            json_encode(
                [
                    'error' => _('The bearer token is not valid.'),
                    'code' => 'auth.token_invalid'
                ]
            )
        );
    }
    /**
     * Test authentication.
     *
     * @return void
     */
    private static function _testAuth()
    {
        $usertoken = self::_headerToken('HTTP_FOG_USER_TOKEN');
        $pwtoken = (new User())
            ->set('token', $usertoken)
            ->load('token');
        // A disabled account's token is refused like a wrong one (#3158
        // U5a): it falls through to basic auth and gets the same 401.
        $userDisabled = $pwtoken->isValid() && $pwtoken->isDisabled();
        if ($pwtoken->isValid() && $pwtoken->get('api') && !$userDisabled) {
            // Bind the token's owner as the acting user so role-based
            // authorization applies to token-authenticated requests.
            self::$FOGUser = $pwtoken;
            self::$_authSource = 'user-token';
            return;
        }
        // A user token was PRESENTED and did not work. Falling through to
        // basic auth is correct -- a client may send neither, or both --
        // but the rejection is a fact, and until now it left no trace at
        // all. Only recorded when something was actually presented: an
        // empty header is not an attempt.
        if ('' !== $usertoken) {
            Audit::record(
                [
                    'type' => Audit::TOKEN_REJECTED,
                    'outcome' => Audit::DENIED,
                    'subjectType' => 'user',
                    // The token is a credential and is not written down. If
                    // it resolved to an account at all, that account's name
                    // is the fact worth keeping; if it did not, there is
                    // nothing to say beyond "a token was refused".
                    'subjectID' => (int)$pwtoken->get('id'),
                    'subjectLabel' => (string)$pwtoken->get('name'),
                    'authSource' => 'user-token',
                    'text' => $userDisabled ? User::DISABLED_REASON : '',
                    'renderable' => 1
                ]
            );
        }
        list($authUser, $authPass) = self::_basicAuthCredentials();
        $auth = self::$FOGUser->passwordValidate(
            $authUser,
            $authPass
        );
        if (!$auth) {
            // Counts only when a credential was presented: a user token (the
            // audit row above) or a basic-auth user or password. A request
            // that sent none of them is a 401 but not an attempt. Each
            // credential that failed counts in its own bucket: the user
            // token was rejected (or the request would have returned above),
            // and the basic credential failed here. So a password guess
            // always reaches its account's bucket, whatever token it carries.
            // A password with no user name counts as the bucket `basic:`.
            if ('' !== $usertoken) {
                RateLimit::authFailed(self::_failIdentity('user-token'));
            }
            if ('' !== $authUser || '' !== $authPass) {
                RateLimit::authFailed(self::_failIdentity('basic'));
            }
            RouteResponse::sendResponse(
                HTTPResponseCodes::HTTP_UNAUTHORIZED,
                json_encode(
                    [
                        'error' => _('Authentication is required.'),
                        'code' => 'auth.unauthenticated'
                    ]
                )
            );
        }
        // passwordValidate() proves the credential; it says nothing about
        // whether this account may use the API. The token branch above
        // tests uAllowAPI, so without the same test here turning "Allow
        // API" off left basic auth as an unaffected way in.
        //
        // Reloading also gives the acting user a fully populated object,
        // matching what the token branch binds -- passwordValidate() only
        // fills in id, name and type on the object it was called against.
        $apiUser = new User((int)self::$FOGUser->get('id'));
        if (!$apiUser->isValid() || !$apiUser->get('api')) {
            // A correct password for an account that may not use the API.
            // Distinct from a bad credential and worth telling apart: this
            // one says somebody's real credential is being used somewhere
            // it is not meant to be.
            Audit::record(
                [
                    'type' => Audit::API_DENIED,
                    'outcome' => Audit::DENIED,
                    'subjectType' => 'user',
                    'subjectID' => (int)$apiUser->get('id'),
                    'subjectLabel' => (string)self::$FOGUser->get('name'),
                    'createdBy' => (string)self::$FOGUser->get('name'),
                    'authSource' => 'basic',
                    'renderable' => 1
                ]
            );
            RateLimit::authFailed(self::_failIdentity('basic'));
            RouteResponse::sendResponse(
                HTTPResponseCodes::HTTP_UNAUTHORIZED,
                json_encode(
                    [
                        'error' => _('Authentication is required.'),
                        'code' => 'auth.unauthenticated'
                    ]
                )
            );
        }
        self::$FOGUser = $apiUser;
        self::$_authSource = 'basic';
    }
    /**
     * The OAuth 2.0 token endpoint (ADR 0054). Everything that decides lives
     * in OAuthToken; this only hands it the request.
     *
     * @return void
     */
    public static function oauthToken()
    {
        OAuthToken::handle(
            self::_oauthTokenRequest(),
            self::_failIdentity('oauth')
        );
    }
    /**
     * The token request as OAuthToken reads it: the Authorization header, the
     * content type, the raw query string and the raw body.
     *
     * A Basic header PHP already decoded into PHP_AUTH_USER is put back into
     * header form, the same recovery _basicAuthCredentials() does. The body is
     * read raw and capped, since this route is open to anyone.
     *
     * @return array
     */
    private static function _oauthTokenRequest()
    {
        $header = '';
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION'] as $key) {
            $value = trim(self::_serverVar($key));
            if ('' !== $value) {
                $header = $value;
                break;
            }
        }
        if ('' === $header && '' !== self::_serverVar('PHP_AUTH_USER')) {
            $header = 'Basic ' . base64_encode(
                self::_serverVar('PHP_AUTH_USER')
                . ':' . self::_serverVar('PHP_AUTH_PW')
            );
        }
        return [
            'authorization' => $header,
            'contentType' => self::_serverVar('CONTENT_TYPE'),
            'query' => self::_serverVar('QUERY_STRING'),
            'body' => (string)file_get_contents(
                'php://input',
                false,
                null,
                0,
                OAuthToken::MAX_BODY + 1
            )
        ];
    }
    /**
     * The host behind this request's client certificate, or null.
     *
     * Principal::verify() does the cryptography; this is the binding: the
     * certificate's key must be the key enrollment stored on exactly one
     * agent seat (one per OS on a host) of a live, non-pending host. A
     * deleted host or a re-enrolled key both come back null, which the gate
     * turns into a 401 -- and a 401 is what tells the agent to drop its
     * certificate and enroll again.
     *
     * @return \FOG\Items\Host|null
     */
    private static function _agentPrincipal()
    {
        $verified = \FOG\Agent\Principal::verify(
            $_SERVER,
            FOG_WEB_DIR . '/management/other/agent-ca-bundle.pem'
        );
        if (null === $verified) {
            // No client certificate reached PHP at all, or it does not
            // chain to the agent CA. That is a TLS or proxy condition, not
            // a statement about this agent's binding.
            Route::$agentAuthReason = 'no_client_certificate';
            return null;
        }
        // A direct statement, NOT getIds('host'): that lookup puts the
        // calling user's site scope into the WHERE, and this request has
        // no user -- the agent IS the host -- so the scope resolves to
        // 1=0 and every agent on the server gets 401. Proved live
        // 2026-09-03: verify() passed, getIds() returned [], poll failed.
        // One indexed column, so this is as cheap as the scoped path.
        //
        // The key is matched to one SEAT (hostAgents: a host holds one per
        // OS). LIMIT 2 in Seat::principal(), because exactly one seat may
        // carry this key. Two would mean the binding is ambiguous, and an
        // ambiguous principal is no principal.
        try {
            $rows = \FOG\Agent\Seat::principal($verified['fingerprint']);
        } catch (\RuntimeException $e) {
            // The database is the thing that is broken. Telling agents to
            // re-enroll would turn one outage into a fleet-wide
            // re-approval.
            Route::$agentAuthReason = 'server_error';
            return null;
        }
        if (1 !== count($rows)) {
            // Zero rows is a certificate bound to no live host, which IS
            // this agent's problem to fix. Two is an ambiguous binding,
            // which re-enrolling cannot resolve and would only add to.
            Route::$agentAuthReason = (count($rows) > 1)
                ? 'ambiguous_certificate'
                : 'unknown_certificate';
            return null;
        }
        $Host = new \FOG\Items\Host((int)$rows[0]['hostID']);
        if (!$Host->isValid()) {
            Route::$agentAuthReason = 'unknown_certificate';
            return null;
        }
        // The request runs as this seat: its OS, and its values in the
        // in-memory host.
        \FOG\Agent\Seat::load($Host, $rows[0]);
        return $Host;
    }
    /**
     * The request paths of the plugin routes that declare themselves public.
     *
     * @return string[]
     */
    private static function _publicPluginPaths()
    {
        $paths = [];
        foreach (Route::pluginRoutes() as $route) {
            if ('public' === $route['auth']) {
                $paths[] = Route::$_webrootbase . ltrim($route['path'], '/');
            }
        }
        return $paths;
    }
}
