<?php
/**
 * Rate limits for the REST API.
 *
 * PHP version 7.4+
 *
 * @category RateLimit
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

use FOG\Base\FOGBase;

/**
 * Three fixed-window limits, counted in `apiRateLimits`. All three are on the
 * REST router. The web sign-in form shares the third (#3633).
 *
 * | Bucket        | Key       | Counts                              | Default       |
 * |---------------|-----------|-------------------------------------|---------------|
 * | principal     | p:<id>    | each request of a signed-in caller  | 1200 / 60 s   |
 * | anonymous     | i:<ip>    | each request to a route that needs  | 300 / 60 s    |
 * |               |           | no sign-in                          |               |
 * | auth-failures | f:<ip>:<h>| each refused presented credential   | 20 / 300 s    |
 *
 * <h> is the first 32 hex characters of the sha256 of the presented identity
 * (RouteAuth::_presentedIdentities(), and nameIdentity() for a user name), so a
 * failure counts against an address AND the credential or user name that
 * failed.
 *
 * The principal id names the caller and not the credential, on every prefix:
 *
 * | Credential                                              | Principal id  |
 * |---------------------------------------------------------|---------------|
 * | a Bearer token that an OAuth client got                 | c:<client id> |
 * | a personal Bearer token, fog-api-token plus             | u:<user id>   |
 * | fog-user-token, basic auth                              |               |
 *
 * So a second token gives no second limit. A key for each token would let one
 * OAuth client with OAuthToken::MAX_LIVE_TOKENS tokens make that many times
 * the requests. An OAuth client does not share the bucket of the user it acts
 * as. The IP is REMOTE_ADDR only (User::requestAddress()). A
 * forwarded-for header is never read, because a caller could write it.
 *
 * FLEET MODEL. The limiter lives in Route::__construct(), and
 * packages/web/api/index.php is the only place that builds a Route, so the
 * request limits cover the REST router and nothing else. The failed sign-in
 * limit also covers the web sign-in form, ProcessLogin::loginPost(), which
 * asks blockedFor() and calls authFailed() itself (#3633). It uses the same
 * bucket as basic auth, so the form and the API share the tries of an address
 * and a user name. The boot menu has its own lockout, Auth\LoginRateLimit.
 * These are the callers of the router. The sizes are the assumptions this
 * model was written for: 10,000 hosts running fog-agent, 50 storage nodes,
 * 500 FOS sessions in an hour, 50 administrators in the web interface.
 *
 *   | Caller                         | Reaches the router?           | Rate at that size                  | Counted? |
 *   |--------------------------------|-------------------------------|------------------------------------|----------|
 *   | fog-agent (client certificate) | yes, /agent/v1/*              | poll every 60 s: 167 req/s total   | NO       |
 *   | web interface (session cookie) | yes                           | one admin: a few req/s             | NO       |
 *   | API token or basic auth        | yes                           | one script: 1 to 20 req/s          | principal|
 *   | monitor on system/status, info | yes, no sign-in               | 20 probes, 1 per 60 s, one IP      | anonymous|
 *   | plugin public route (IdP back) | yes, no sign-in               | 5000 sign-ins in 15 min: 6 / min   | anonymous|
 *   | storage node                   | no: status/*.php, HMAC signed | 0 req/s                            | -        |
 *   | FOS (500 boots an hour)        | no: service/*.php, status/*.php| 0 req/s                           | -        |
 *   | legacy FOG client              | no: service/*.php             | 0 req/s                            | -        |
 *   | PHP daemons (packages/service) | no: they read the database    | 0 req/s                            | -        |
 *
 * EXEMPT BY CONSTRUCTION
 *  - /agent/v1/*. It is certificate-authenticated machine traffic at fleet
 *    scale (167 req/s for 10,000 agents) and has no principal to count. It
 *    never reads the settings or the tables here. Route::__construct() tests
 *    the anchored agent prefix, the same test the agent gate uses, so a path
 *    that merely contains the segment is not exempt.
 *  - Every session-cookie request: a person in the web interface, already
 *    CSRF-gated, and the dashboard polls from there.
 *  - The routes that reach no limiter call at all: the storage node, FOS,
 *    legacy client and daemon traffic of the table is not REST.
 *
 * The defaults do not throttle any caller above. The nearest is one script at
 * 20 req/s, which equals the 1200 per minute default exactly; an integration
 * that runs faster raises FOG_API_RATE_LIMIT_PER_MINUTE or sets it to 0.
 *
 * FAILED SIGN-INS. A 401 from RouteAuth::_testToken(), _testBearer() or _testAuth() counts
 * one failure for the caller's IP and the identity of each credential that
 * failed, but only when a credential was PRESENTED: the cases that write a
 * rejection row to the audit trail, plus a bad basic-auth user or password.
 * A request that sent no credential at all also ends in a 401, and counts
 * nothing: it is not an attempt, and counting it would let one misconfigured
 * client lock itself out. A request presents up to three identities
 * (fog-api-token, fog-user-token, basic auth), or one (a Bearer token).
 * Before any credential is tested, refuseBlockedSource() reads the failures of
 * that IP and each presented identity, and when ANY is at the limit it
 * answers 429 `rate_limit.auth_failures` and tests nothing. So a correct
 * credential from an address is refused until the window ends only if one of
 * its identities used up its failures from that address. A different
 * identity behind the same address (a reverse proxy, a shared NAT) is
 * unaffected, so one script with a stale token locks out only itself.
 *
 * What the limit caps: passwords per address and account name, and not
 * tokens per guess. RouteAuth::_presentedIdentities() says why that is accepted
 * and how the identities are read. Only a hash of each is stored, and the
 * answer never depends on whether an account exists.
 * FOG_API_AUTH_FAIL_LIMIT=0 disables the failed sign-in limit; the window is
 * at least 1 second.
 *
 * SECURITY. This class sits in the authentication path and can only refuse
 * EARLIER. Every public gate returns void, except blockedFor(), which returns
 * the seconds to wait and never "authenticated": none returns a verdict that
 * the caller could read as "authenticated", and none changes who is allowed.
 * The credential tests run, unchanged, whenever the gate does not answer 429.
 *
 * FAIL OPEN. If the settings or the table cannot be read, no limit applies
 * and one error_log line names the failure. A broken limiter must never take
 * the API down. A setting that is not a number reads as its default, and the
 * enable switch is on only for a stored 1, so a server that has not run the
 * schema step has no limit.
 *
 * HEADERS. A limited response, success included, carries the IETF
 * draft-ietf-httpapi-ratelimit-headers fields
 * `RateLimit-Policy: "<name>";q=<quota>;w=<window>` and
 * `RateLimit: "<name>";r=<remaining>;t=<seconds to reset>`. A 429 adds
 * Retry-After in seconds.
 *
 * @category RateLimit
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class RateLimit extends FOGBase
{
    /**
     * The window of the principal and anonymous buckets, in seconds.
     */
    const MINUTE = 60;
    /**
     * Defaults, used when a setting is not a number.
     */
    const DEFAULT_PER_MINUTE = 1200;
    const DEFAULT_ANON_PER_MINUTE = 300;
    const DEFAULT_AUTH_FAIL_LIMIT = 20;
    const DEFAULT_AUTH_FAIL_WINDOW = 300;
    /**
     * Rows whose window ended more than this many seconds ago are deleted.
     */
    const PRUNE_AGE = 3600;
    /**
     * The most rows one clean-up deletes.
     */
    const PRUNE_LIMIT = 500;
    /**
     * A clean-up runs on about one request in this many.
     */
    private const PRUNE_ONE_IN = 100;
    /**
     * Whether this request already logged a failure of the limiter.
     *
     * @var bool
     */
    private static $_logged = false;
    /**
     * The settings, or null when the limiter is off.
     *
     * @return array|null enabled limits: perMinute, anonPerMinute,
     *                    failLimit, failWindow
     */
    private static function _settings()
    {
        if ('1' !== trim((string)self::getSetting('FOG_API_RATE_LIMIT_ENABLED'))) {
            return null;
        }
        list($perMinute, $anon, $failLimit, $failWindow) = self::getSetting(
            [
                'FOG_API_RATE_LIMIT_PER_MINUTE',
                'FOG_API_RATE_LIMIT_ANON_PER_MINUTE',
                'FOG_API_AUTH_FAIL_LIMIT',
                'FOG_API_AUTH_FAIL_WINDOW'
            ]
        );

        return [
            'perMinute' => self::_number($perMinute, self::DEFAULT_PER_MINUTE),
            'anonPerMinute' => self::_number($anon, self::DEFAULT_ANON_PER_MINUTE),
            'failLimit' => self::_number($failLimit, self::DEFAULT_AUTH_FAIL_LIMIT),
            'failWindow' => max(
                1,
                self::_number($failWindow, self::DEFAULT_AUTH_FAIL_WINDOW)
            ),
        ];
    }
    /**
     * A setting as a whole number of 0 or more.
     *
     * @param mixed $value   The stored value.
     * @param int   $default What a value that is not a number reads as.
     *
     * @return int
     */
    private static function _number($value, $default)
    {
        $value = trim((string)$value);
        if ('' === $value || !ctype_digit($value)) {
            return $default;
        }

        return (int)$value;
    }
    /**
     * The requests over the limit in the current minute, for the metrics
     * (ADR 0067 D5). Reads only.
     *
     * A bucket counts the requests that were refused as well, so what is above
     * the limit is what was refused.
     *
     * @param int $now The time.
     *
     * @throws \PDOException when the table cannot be read. Unlike the gates,
     *                       this does not fail open: a 0 would be false.
     *
     * @return int 0 when the limits are off.
     */
    public static function overLimitTotal($now)
    {
        $settings = self::_settings();
        $limits = array_filter(
            [
                'p' => $settings['perMinute'] ?? 0,
                'i' => $settings['anonPerMinute'] ?? 0
            ]
        );
        if ([] === $limits) {
            return 0;
        }
        $over = [];
        $ranges = [];
        foreach ($limits as $kind => $limit) {
            // ';' is the byte after ':', so this holds each key of the kind.
            $range = "`rlKey` >= '$kind:' AND `rlKey` < '$kind;' AND `rlCount` > " . (int)$limit;
            $over[] = "WHEN $range THEN `rlCount` - " . (int)$limit;
            $ranges[] = "($range)";
        }

        return self::_total(
            'SUM(CASE ' . implode(' ', $over) . ' ELSE 0 END)',
            '(' . implode(' OR ', $ranges) . ')',
            self::_windowStart($now, self::MINUTE)
        );
    }
    /**
     * The failed sign-ins in the current failure window, for the metrics
     * (ADR 0067 D5). Reads only.
     *
     * @param int $now The time.
     *
     * @throws \PDOException when the table cannot be read.
     *
     * @return int 0 when the limit is off.
     */
    public static function failedSignInTotal($now)
    {
        $settings = self::_settings();
        if (null === $settings || $settings['failLimit'] < 1) {
            return 0;
        }

        return self::_total(
            'SUM(`rlCount`)',
            "`rlKey` >= 'f:' AND `rlKey` < 'f;'",
            self::_windowStart($now, $settings['failWindow'])
        );
    }
    /**
     * One sum over the buckets of one window.
     *
     * @param string $sum   The sum, built here from fixed text and numbers.
     * @param string $where The keys, built the same way.
     * @param int    $start The start of the window.
     *
     * @throws \PDOException when the table cannot be read.
     *
     * @return int
     */
    private static function _total($sum, $where, $start)
    {
        $statement = self::$DB->link()->prepare(
            "SELECT $sum FROM `apiRateLimits` WHERE $where AND `rlWindow` = :start"
        );
        $statement->execute([':start' => $start]);
        $total = (int)$statement->fetchColumn();
        $statement->closeCursor();

        return $total;
    }
    /**
     * Logs a failure of the limiter once per request, then lets the request
     * through (see FAIL OPEN).
     *
     * @param \Throwable $e The failure.
     *
     * @return void
     */
    private static function _failOpen(\Throwable $e)
    {
        if (self::$_logged) {
            return;
        }
        self::$_logged = true;
        error_log(
            'FOG API: rate limiter unavailable, no limit applied: '
            . self::shortName($e) . ': ' . $e->getMessage()
        );
    }
    /**
     * Adds one to a bucket and reads it back.
     *
     * One atomic statement does the add and hands back THIS request's own
     * count: the upsert stores LAST_INSERT_ID(<new count>), and the
     * connection reads that value back. Two concurrent requests therefore
     * get two different counts (a separate read could hand both the same
     * one). A row from an older window restarts at 1.
     *
     * LAST_INSERT_ID(expr) returns expr and also stores it as the
     * connection's last-insert-id, which SELECT LAST_INSERT_ID() reads back
     * with no user variable (MySQL 8.0.13+ deprecates assigning one inside
     * an expression). It overwrites that value, so it must never run between
     * an INSERT and the lastInsertId() read of that INSERT. Every reader
     * today reads right after its own INSERT (for example FOGController.php
     * and Idempotency.php), and `apiRateLimits` has no AUTO_INCREMENT
     * column, so nothing else reads this value. The new window is bound
     * again under its own placeholder names (a native prepare cannot reuse
     * one name) instead of VALUES(), which MySQL 8.0.20+ also deprecates.
     *
     * @param string $key    The bucket key.
     * @param int    $window The window length in seconds.
     * @param int    $now    The time.
     *
     * @throws \PDOException when the table cannot be used.
     *
     * @return int The count in the current window, this request included.
     */
    private static function _add($key, $window, $now)
    {
        $start = self::_windowStart($now, $window);
        $pdo = self::$DB->link();
        $pdo->prepare(
            'INSERT INTO `apiRateLimits` (`rlKey`, `rlWindow`, `rlCount`) '
            . 'VALUES (:key, :window, LAST_INSERT_ID(1)) '
            . 'ON DUPLICATE KEY UPDATE '
            . '`rlCount` = LAST_INSERT_ID(IF(`rlWindow` = :same, '
            . '`rlCount` + 1, 1)), '
            . '`rlWindow` = :next'
        )->execute(
            [
                ':key' => $key,
                ':window' => $start,
                ':same' => $start,
                ':next' => $start
            ]
        );
        $statement = $pdo->query('SELECT LAST_INSERT_ID()');
        $count = (int)$statement->fetchColumn();
        $statement->closeCursor();
        if (1 === random_int(1, self::PRUNE_ONE_IN)) {
            self::_prune($now);
        }

        return $count;
    }
    /**
     * The start of the window that holds a time.
     *
     * @param int $now    The time, in seconds.
     * @param int $window The window length, in seconds.
     *
     * @return int
     */
    private static function _windowStart($now, $window)
    {
        return $now - ($now % $window);
    }
    /**
     * Delete old bucket rows. Bounded, so one request never pays for a backlog.
     *
     * @param int $now The current time, in seconds.
     *
     * @throws \PDOException when the table cannot be used.
     *
     * @return void
     */
    private static function _prune($now)
    {
        self::$DB->link()->prepare(
            'DELETE FROM `apiRateLimits` WHERE `rlWindow` < :cutoff LIMIT '
            . (int)self::PRUNE_LIMIT
        )->execute([':cutoff' => $now - self::PRUNE_AGE]);
    }
    /**
     * The count of a bucket in the window that starts at $start.
     *
     * @param string $key   The bucket key.
     * @param int    $start The start of the current window.
     *
     * @throws \PDOException when the table cannot be used.
     *
     * @return int 0 when the bucket has no row in that window.
     */
    private static function _read($key, $start)
    {
        $statement = self::$DB->link()->prepare(
            'SELECT `rlWindow`, `rlCount` FROM `apiRateLimits` WHERE `rlKey` = :key'
        );
        $statement->execute([':key' => $key]);
        $row = $statement->fetch(\PDO::FETCH_ASSOC);
        $statement->closeCursor();
        if (!is_array($row) || (int)$row['rlWindow'] !== (int)$start) {
            return 0;
        }

        return (int)$row['rlCount'];
    }
    /**
     * Sends the two RateLimit headers.
     *
     * @param string $name   The policy name.
     * @param int    $limit  The quota.
     * @param int    $window The window in seconds.
     * @param int    $count  The count in this window.
     * @param int    $now    The time.
     *
     * @return int Seconds until the window resets.
     */
    private static function _headers($name, $limit, $window, $count, $now)
    {
        $reset = $window - ($now % $window);
        if (!headers_sent()) {
            header(sprintf('RateLimit-Policy: "%s";q=%d;w=%d', $name, $limit, $window));
            header(
                sprintf(
                    'RateLimit: "%s";r=%d;t=%d',
                    $name,
                    max(0, $limit - $count),
                    $reset
                )
            );
        }

        return $reset;
    }
    /**
     * Answers 429 and ends the request.
     *
     * @param string $code  rate_limit.exceeded or rate_limit.auth_failures.
     * @param string $text  The message.
     * @param int    $reset Seconds until the window resets.
     *
     * @return void
     */
    private static function _refuse($code, $text, $reset)
    {
        Route::refuse(
            HTTPResponseCodes::HTTP_TOO_MANY_REQUESTS,
            $code,
            $text,
            ['Retry-After: ' . max(1, (int)$reset)]
        );
    }
    /**
     * Counts one request of a signed-in caller, or answers 429.
     *
     * Called after the credential tests bound the acting user.
     *
     * @param string $principal The bucket id: c:<client id> or u:<user id>.
     *
     * @return void
     */
    public static function countPrincipal($principal)
    {
        self::_countBucket(
            'principal',
            'p:' . $principal,
            'perMinute',
            self::MINUTE
        );
    }
    /**
     * Counts one request to a route that needs no sign-in, or answers 429.
     *
     * @param string $ip REMOTE_ADDR. '' (no address) is not counted.
     *
     * @return void
     */
    public static function countAnonymous($ip)
    {
        if ('' === $ip) {
            return;
        }
        self::_countBucket(
            'anonymous',
            'i:' . $ip,
            'anonPerMinute',
            self::MINUTE
        );
    }
    /**
     * The shared body of countPrincipal() and countAnonymous().
     *
     * @param string $name    The policy name.
     * @param string $key     The bucket key.
     * @param string $setting The limit's name in _settings().
     * @param int    $window  The window in seconds.
     *
     * @return void
     */
    private static function _countBucket($name, $key, $setting, $window)
    {
        $over = null;
        try {
            $settings = self::_settings();
            $limit = null === $settings ? 0 : $settings[$setting];
            if ($limit < 1) {
                return;
            }
            $now = time();
            $count = self::_add(substr($key, 0, 191), $window, $now);
            $reset = self::_headers($name, $limit, $window, $count, $now);
            if ($count > $limit) {
                $over = $reset;
            }
        } catch (\Throwable $e) {
            self::_failOpen($e);

            return;
        }
        if (null !== $over) {
            self::_refuse(
                'rate_limit.exceeded',
                _('Too many requests. Retry after the time in the Retry-After header.'),
                $over
            );
        }
    }
    /**
     * The bucket key of the failed sign-ins of one address and identity.
     *
     * Only a hash prefix of the identity is stored: the table must never
     * hold a credential or a user name. 2 + 45 (IPv6) + 1 + 32 is 80
     * characters, inside the 191 of the key column.
     *
     * @param string $ip       REMOTE_ADDR.
     * @param string $identity The presented identity, not ''.
     *
     * @return string
     */
    private static function _failKey($ip, $identity)
    {
        return 'f:' . $ip . ':' . substr(hash('sha256', $identity), 0, 32);
    }
    /**
     * The identity of a user name that signs in with a password: basic auth
     * and the web sign-in form, which therefore share one bucket (#3633), and
     * the name counts of Auth\LoginRateLimit.
     *
     * It folds everything that a directory or the `uName` lookup (a
     * utf8mb3_general_ci column) can take for the same name: compatibility
     * forms (NFKD, with the intl extension), marks, control and format
     * characters, white space anywhere, case, and the part from the first
     * `@`. So two people can share a bucket at one address. That is accepted:
     * two buckets for one account is not. FOG does not require intl, so
     * without it a precomposed `admín` and `admin` keep two buckets.
     *
     * A name that is not UTF-8 is folded as bytes. Every name that folds to
     * nothing is the one empty identity.
     *
     * @param string $name The presented user name. '' is its own identity.
     *
     * @return string
     */
    public static function nameIdentity($name)
    {
        $name = (string)$name;
        if (mb_check_encoding($name, 'UTF-8')) {
            if (class_exists('Normalizer')) {
                $folded = \Normalizer::normalize($name, \Normalizer::FORM_KD);
                $name = is_string($folded) ? $folded : $name;
            }
            $name = mb_strtolower(
                (string)preg_replace('/[\p{M}\p{C}\p{Z}\s]+/u', '', $name),
                'UTF-8'
            );
        } else {
            // The bytes that trim() drops, anywhere in the name.
            $name = strtolower(str_replace([" ", "\t", "\n", "\r", "\0", "\x0B"], '', $name));
        }

        return 'basic:' . explode('@', $name, 2)[0];
    }
    /**
     * The seconds until the window ends when this IP and ANY of the
     * identities used their failed sign-ins, else 0.
     *
     * Reads the counts, changes nothing and does not answer the request. It
     * reads one bucket per identity (at most three), and the answer depends
     * only on the counts, never on whether an account exists. A limiter that
     * cannot be read answers 0 (FAIL OPEN).
     *
     * @param string     $ip         REMOTE_ADDR. '' (no address) is never
     *                               blocked.
     * @param array      $identities The presented identities.
     * @param array|null $policy     Set when blocked, for the RateLimit
     *                               headers: limit, window, count, now.
     *
     * @return int
     */
    public static function blockedFor($ip, array $identities, &$policy = null)
    {
        $policy = null;
        if ('' === $ip || [] === $identities) {
            return 0;
        }
        try {
            $settings = self::_settings();
            if (null === $settings || $settings['failLimit'] < 1) {
                return 0;
            }
            $window = $settings['failWindow'];
            $now = time();
            foreach ($identities as $identity) {
                $count = self::_read(
                    self::_failKey($ip, (string)$identity),
                    self::_windowStart($now, $window)
                );
                if ($count >= $settings['failLimit']) {
                    $policy = [
                        'limit' => $settings['failLimit'],
                        'window' => $window,
                        'count' => $count,
                        'now' => $now
                    ];

                    return $window - ($now % $window);
                }
            }
        } catch (\Throwable $e) {
            self::_failOpen($e);
        }

        return 0;
    }
    /**
     * Answers 429 when this IP and ANY presented identity already used their
     * failed sign-ins, before any credential is tested.
     *
     * Reads the counts (blockedFor()) and changes nothing. A request under
     * the limit returns and the credential tests run as they always did.
     *
     * @param string        $ip         REMOTE_ADDR. '' (no address) is not
     *                                  checked.
     * @param array         $identities The identities the request presents,
     *                                  from RouteAuth::_presentedIdentities(). An
     *                                  empty list (nothing presented) is not
     *                                  checked.
     * @param callable|null $onRefuse   Called once, just before the 429 is
     *                                  sent, for a caller that audits it. Not
     *                                  called when the request is allowed.
     *
     * @return void
     */
    public static function refuseBlockedSource(
        $ip,
        array $identities,
        $onRefuse = null
    ) {
        if (self::blockedFor($ip, $identities, $policy) < 1) {
            return;
        }
        $reset = self::_headers(
            'auth-failures',
            $policy['limit'],
            $policy['window'],
            $policy['count'],
            $policy['now']
        );
        if (null !== $onRefuse) {
            $onRefuse();
        }
        self::_refuse(
            'rate_limit.auth_failures',
            _('Too many failed sign-in attempts. Retry after the time in the Retry-After header.'),
            $reset
        );
    }
    /**
     * Records one failed sign-in for the caller's IP and identity.
     *
     * Called just before a 401 from a credential test is sent, and only when
     * the caller presented a credential. It never answers, and a failure to
     * count is only logged.
     *
     * @param string $identity The presented identity from
     *                         RouteAuth::_failIdentity() or nameIdentity(),
     *                         the same value blockedFor() read. '' counts
     *                         nothing.
     *
     * @return void
     */
    public static function authFailed($identity)
    {
        try {
            $ip = \FOG\Items\User::requestAddress();
            if ('' === $ip || '' === $identity) {
                return;
            }
            $settings = self::_settings();
            if (null === $settings || $settings['failLimit'] < 1) {
                return;
            }
            self::_add(
                self::_failKey($ip, $identity),
                $settings['failWindow'],
                time()
            );
        } catch (\Throwable $e) {
            self::_failOpen($e);
        }
    }
    /**
     * The key prefix shared by the refusal audit rows of one address, reason
     * and client, in every window. The key of one window is this prefix plus
     * the window start.
     *
     * Only a hash of the reason and the client's numeric row id is stored:
     * no credential, client id or secret reaches the table. 2 + 45 (IPv6) +
     * 1 + 32 + 1 is 81 characters, and the 10-digit window start makes a
     * key of 91 at most, inside the 191 of the key column.
     *
     * @param string $ip          REMOTE_ADDR.
     * @param string $reason      The fixed refusal reason.
     * @param int    $clientRowId The client's row id, 0 when there is none.
     *
     * @return string
     */
    private static function _auditPrefix($ip, $reason, $clientRowId)
    {
        // REMOTE_ADDR is not validated. An address longer than 45 characters
        // (the longest IPv6 text) is replaced by 'h' plus a hash of it, so
        // the key stays well under the 191 of the rlKey column.
        if (strlen($ip) > 45) {
            $ip = 'h' . substr(hash('sha256', $ip), 0, 32);
        }

        return 'a:' . $ip . ':'
            . substr(hash('sha256', $reason . '|' . (int)$clientRowId), 0, 32)
            . ':';
    }
    /**
     * Decides whether an unauthenticated endpoint writes an audit row for a
     * refused request (ADR 0054 D7, scorecard row 48).
     *
     * One row per address, client, reason and minute. Each window has its own
     * `apiRateLimits` row (key a:<ip>:<hash of the reason and client>:<window
     * start>). The request whose atomic count (_add()) is 1 writes the audit
     * row. It carries into that row the requests that the older window rows
     * of the same address, client and reason did not write (rlCount - 1
     * each). It counts a row only when its own DELETE of that row, at the
     * count it read, removes it. So two writers never count one row twice,
     * and a row that grew after the read is left for a later writer.
     * Limits of this design:
     * - a request that read the clock just before a minute ended can reach
     *   the database after the next window's writer deleted that row; it
     *   then counts 1 and writes one extra audit row;
     * - _prune() can delete a row before a writer reads it, which loses its
     *   count;
     * - a database error part way through the carry returns the count so
     *   far; the window rows it did not reach stay for a later writer;
     * - the count of the last window is lost when no later refusal with the
     *   same address, client and reason arrives within PRUNE_AGE (3600 s);
     * - while the limiter database fails, every refusal writes an audit row;
     * - the key holds the address, so an IPv6 /64 that rotates addresses
     *   gets a row per address;
     * - it runs even when the rate limiter is disabled: the audit flood risk
     *   does not depend on the limiter.
     * The audit log is never read. Only the address, the window and a hash of
     * the reason and client are stored.
     *
     * @param string $ip          REMOTE_ADDR (User::requestAddress()). '' is
     *                            keyed as '-'.
     * @param string $reason      The fixed refusal reason, e.g.
     *                            error=invalid_client.
     * @param int    $clientRowId The client's row id, 0 when there is none.
     *
     * @return int|null null: this request is counted and writes no row. An
     *                  int: write the row, carrying that many suppressed
     *                  requests of the earlier window. A limiter error
     *                  writes the row (0).
     */
    public static function auditSlot($ip, $reason, $clientRowId = 0)
    {
        // An empty address is keyed as '-', so it is deduplicated too.
        if ('' === $ip) {
            $ip = '-';
        }
        // Set before the try: an error part way through the carry still
        // reports the window rows this writer already deleted.
        $suppressed = 0;
        try {
            $now = time();
            $start = self::_windowStart($now, self::MINUTE);
            $prefix = self::_auditPrefix($ip, (string)$reason, $clientRowId);
            $count = self::_add($prefix . $start, self::MINUTE, $now);
            if ($count > 1) {
                return null;
            }
            // The writer of this window: collect the older window rows. The
            // prefix ends in ':', so the half-open range [prefix, prefix with
            // its last ':' raised to ';') holds exactly the keys that start
            // with it, because rlKey is utf8mb3_bin and so sorts in byte
            // order. A range on rlKey uses the primary key; no LIKE, so no
            // wildcard in the address can widen it.
            $pdo = self::$DB->link();
            $statement = $pdo->prepare(
                'SELECT `rlKey`, `rlCount` FROM `apiRateLimits` '
                . 'WHERE `rlKey` >= :low AND `rlKey` < :high '
                . 'AND `rlWindow` < :start'
            );
            $statement->execute(
                [
                    ':low' => $prefix,
                    ':high' => substr($prefix, 0, -1) . ';',
                    ':start' => $start
                ]
            );
            $rows = $statement->fetchAll(\PDO::FETCH_ASSOC);
            $statement->closeCursor();
            // Delete at the count that was read. Only the request whose
            // DELETE removed the row adds its count.
            $delete = $pdo->prepare(
                'DELETE FROM `apiRateLimits` WHERE `rlKey` = :key '
                . 'AND `rlCount` = :count AND `rlWindow` < :start'
            );
            foreach ($rows as $row) {
                $delete->execute(
                    [
                        ':key' => $row['rlKey'],
                        ':count' => (int)$row['rlCount'],
                        ':start' => $start
                    ]
                );
                if (1 === $delete->rowCount()) {
                    $suppressed += max(0, (int)$row['rlCount'] - 1);
                }
            }

            return $suppressed;
        } catch (\Throwable $e) {
            self::_failOpen($e);

            // The window rows already deleted are counted here, or lost.
            return $suppressed;
        }
    }
}
