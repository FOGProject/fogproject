<?php
/**
 * Conditional requests on one REST API object: ETag, If-Match, If-None-Match.
 *
 * PHP version 7.4+
 *
 * @category ETag
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

use FOG\Base\FOGBase;
use FOG\Items\Setting;
use FOG\Util\StoredSecret;

/**
 * The entity tag of a stored object, the header tests, and the object lock.
 *
 * THE TAG. `GET /{class}/{id}` sends `ETag: "<32 hex>"`. The tag is the first
 * 32 hex characters of the HMAC-SHA256 of the object's STORED row: its
 * databaseFields values as loaded, JSON-encoded in field order, keyed with
 * the per-install secret FOG_API_ETAG_KEY (see key()). It is not made from
 * the response body, because the body carries expansions and plugin items
 * that are not the state of the object.
 *
 * WHY KEYED. The row holds fields the response strips: a storage node's
 * `pass`, a host's ADPass and productKey, an LDAP bind password. They stay in
 * the input so that a concurrent change to a hidden field still fails
 * If-Match. A bare hash would let any reader of the tag test password
 * guesses offline against it. The key stays on the server, so the tag
 * confirms no guess.
 *
 * THE RACE THE TAG ALONE DOES NOT CLOSE. Two PUTs can both load the row,
 * both compare the tag and both pass. FOGController::save() writes only the
 * fields a request changed (#2692), so two PUTs of different fields both
 * land. Two PUTs of the same field do not: the second overwrites the first,
 * though its tag was stale and it should have failed with 412. So a request
 * that carries If-Match holds a MySQL advisory lock,
 * GET_LOCK(<name of the database, table and id>, 5), around load, compare
 * and save. The
 * second request waits, then loads the row the first one saved, and fails the
 * compare with 412. A lock that is not free in 5 seconds answers 503
 * `server.busy` with Retry-After: 1.
 *
 * A request without If-Match takes no lock and behaves as it always did.
 *
 * TWO COMPARES FOR If-Match (ADR 0050). /api/v2 compares strongly, as RFC 9110
 * section 13.1.1 says: a weak tag, or one with a suffix, never matches. v1 and
 * the unversioned routes are frozen, so they keep accepting a tag that a web
 * server changed when it compressed the answer (#3238). nginx makes W/"x" of
 * the header, and Apache makes "x-gzip". So each v2 body also holds the tag,
 * in `etag`: no web server changes a body. A v2 client sends that value.
 *
 * The lock belongs to the database connection. Route::sendResponse() ends the
 * request with exit(), which skips a `finally` block, but the connection
 * closes at the end of the request and MySQL then frees the lock. unlock() is
 * still called on the normal path so a long-running caller does not keep it.
 *
 * @category ETag
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ETag extends FOGBase
{
    /**
     * Seconds GET_LOCK() waits for the object lock.
     */
    const LOCK_SECONDS = 5;
    /**
     * The globalSettings key of the tag key.
     */
    const KEY_SETTING = 'FOG_API_ETAG_KEY';
    /**
     * The tag key, once read or generated in this request.
     *
     * @var string|null
     */
    private static $_key = null;
    /**
     * The hash of a stored key that is sealed and does not open, or null.
     *
     * @var string|null
     */
    private static $_sealed = null;
    /**
     * The If-Match header, or '' when the request has none (or a blank one).
     *
     * @return string
     */
    public static function ifMatch()
    {
        return (string)Route::requestHeader('HTTP_IF_MATCH');
    }
    /**
     * The If-None-Match header, or '' when the request has none.
     *
     * @return string
     */
    public static function ifNoneMatch()
    {
        return (string)Route::requestHeader('HTTP_IF_NONE_MATCH');
    }
    /**
     * A key for what a client sends back in a later request (a v2 cursor).
     *
     * It is key(), but the same in every request also when the stored key does
     * not open: key() then answers one that ends with the request, and every
     * second page would be a 422. The sealed text is as private as the row.
     *
     * @return string
     */
    public static function lastingKey()
    {
        $key = self::key();

        return null === self::$_sealed ? $key : self::$_sealed;
    }
    /**
     * The per-install key of the entity tags, generated on first use.
     *
     * It is not a node key: those authenticate storage nodes, and a tag key
     * is a different power, so one must not stand in for the other. Changing
     * the setting only invalidates the tags that clients hold.
     *
     * @return string
     */
    public static function key()
    {
        // Remembered for the request: getSetting() may still answer its
        // pre-save value, and a PUT builds two tags (the compare and the
        // answer). Two keys would make the second tag useless.
        if (null !== self::$_key) {
            return self::$_key;
        }
        $key = self::getSetting(self::KEY_SETTING);
        if (empty($key)) {
            $key = bin2hex(random_bytes(32));
            // A stored key that is sealed and does not open reads '' (#3156).
            // It is never regenerated over: that would replace a key the
            // right stored.key still opens. This request gets a key of its
            // own and stores none, so the tags of this request agree.
            // fetch_all, so a missing row is an empty list, not 'Array'.
            $rows = (array)self::$DB->query(
                sprintf(
                    'SELECT `settingValue` FROM `globalSettings` '
                    . 'WHERE `settingKey` = %s LIMIT 1',
                    self::$DB->escape(self::KEY_SETTING)
                )
            )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();
            $raw = (string)($rows[0]['settingValue'] ?? '');
            if (StoredSecret::isSealed(trim($raw))) {
                self::$_key = $key;
                self::$_sealed = hash('sha256', $raw);
                return $key;
            }
            (new Setting())
                ->set('name', self::KEY_SETTING)
                ->set('description', 'Auto-generated key for API ETags. Do not edit; changing it only invalidates outstanding ETags.')
                ->set('value', $key)
                ->set('category', 'API System')
                ->save();
        }
        self::$_key = $key;

        return $key;
    }
    /**
     * The entity tag of a loaded object.
     *
     * The tag is an HMAC under the install key. See WHY KEYED in the class
     * docblock.
     *
     * @param object $entity The loaded object.
     * @param array  $fields The databaseFields names, in declared order.
     *
     * @return string The tag with its quotes, e.g. "0123...".
     */
    public static function forEntity($entity, array $fields)
    {
        $data = (array)$entity->get();
        $row = [];
        foreach ($fields as $name) {
            $row[$name] = $data[$name] ?? null;
        }
        $json = json_encode(
            $row,
            JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE
        );

        return '"' . substr(hash_hmac('sha256', (string)$json, self::key()), 0, 32) . '"';
    }
    /**
     * Whether a header's list of tags names $tag.
     *
     * `*` matches any tag. Each listed tag is compared after the changes a
     * web server makes when it compresses the answer (#3238): nginx weakens
     * the tag to W/"x", Apache's mod_deflate appends -gzip ("x-gzip") and
     * mod_brotli appends -br. RFC 9110 has If-Match compare strongly, which
     * would refuse every client that accepts gzip. FOG's tag comes from the
     * stored row, not the response bytes (see forEntity()), so an altered
     * copy still names the same version, and If-Match and If-None-Match
     * compare the same way on v1. An If-Match on v2 is $strong.
     *
     * @param string $header The If-Match or If-None-Match header value.
     * @param string $tag    The current tag, with its quotes.
     * @param bool   $strong Whether only the unchanged tag matches.
     *
     * @return bool
     */
    public static function matches($header, $tag, $strong = false)
    {
        $header = trim((string)$header);
        if ('' === $header) {
            return false;
        }
        if ('*' === $header) {
            return true;
        }
        foreach (explode(',', $header) as $part) {
            $part = trim($part);
            if ($strong) {
                if ($part === $tag) {
                    return true;
                }
                continue;
            }
            if (0 === strpos($part, 'W/')) {
                $part = substr($part, 2);
            }
            // FOG's own tag is 32 hex characters, so it never ends this way.
            $part = (string)preg_replace('/-(?:gzip|br)"$/', '"', $part);
            if ($part === $tag) {
                return true;
            }
        }

        return false;
    }
    /**
     * Sends the ETag header.
     *
     * @param string $tag The tag with its quotes.
     *
     * @return void
     */
    public static function send($tag)
    {
        if (!headers_sent()) {
            header('ETag: ' . $tag);
        }
    }
    /**
     * The lock name for one object. A MySQL lock name is for the whole server,
     * so the name has the database in it: two FOG databases on one server have
     * the same ids. It is a hash, because MySQL limits a name to 64 characters.
     *
     * @param string $table The table of the class.
     * @param int    $id    The object id.
     *
     * @return string
     */
    private static function _lockName($table, $id)
    {
        $db = (string)self::$DB->link()->query('SELECT DATABASE()')->fetchColumn();

        return 'fog_etag_' . md5($db . '.' . $table . '.' . (int)$id);
    }
    /**
     * Takes the object lock, or throws a 503.
     *
     * @param string $table The table of the class.
     * @param int    $id    The object id.
     *
     * @throws RouteProblem 503 when the lock stays busy.
     *
     * @return string The lock name, for unlock().
     */
    public static function lock($table, $id)
    {
        $name = null;
        $got = null;
        try {
            $name = self::_lockName($table, $id);
            $statement = self::$DB->link()->prepare('SELECT GET_LOCK(:name, :wait)');
            $statement->execute([':name' => $name, ':wait' => self::LOCK_SECONDS]);
            $got = $statement->fetchColumn();
            $statement->closeCursor();
        } catch (\Throwable $e) {
            Problem::logInternal($e, 'object lock');
        }
        if ('1' !== (string)$got) {
            // 0 is a timeout, NULL (or a thrown error) is a database that
            // cannot lock. Either way the caller may retry.
            throw RouteProblem::coded(
                HTTPResponseCodes::HTTP_SERVICE_UNAVAILABLE,
                'server.busy',
                _('The object is being changed by another request. Try again.'),
                ['Retry-After: 1']
            );
        }

        return $name;
    }
    /**
     * Frees the object lock.
     *
     * @param string|null $name What lock() returned, or null for no lock.
     *
     * @return void
     */
    public static function unlock($name)
    {
        if (null === $name) {
            return;
        }
        try {
            $statement = self::$DB->link()->prepare('SELECT RELEASE_LOCK(:name)');
            $statement->execute([':name' => $name]);
            $statement->closeCursor();
        } catch (\Throwable $e) {
            Problem::logInternal($e, 'object unlock');
        }
    }
}
