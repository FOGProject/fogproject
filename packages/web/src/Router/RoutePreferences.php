<?php
/**
 * User preference and saved filter routes: a signed-in user's stored preferences and the saved filters they may see or manage.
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

use FOG\Auth\Authorization;
use FOG\Auth\Identity;
use FOG\Base\FOGBase;
use FOG\Items\User;
use FOG\Managers\SavedFilterManager;
use FOG\Managers\UserPrefManager;

/**
 * User preference and saved filter routes: a signed-in user's stored preferences and the saved filters they may see or manage.
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class RoutePreferences extends FOGBase
{
    /**
     * Answers with every preference the calling user holds.
     *
     * @return array
     */
    public static function userprefs()
    {
        $prefs = (new UserPrefManager())->fetchAll(
            (int)self::$FOGUser->get('id')
        );
        // The document says `prefs` is an object (key => value). PHP encodes
        // an empty map as [], so a user with no preference got an array. v1
        // sends {}. The unversioned answer stays as it was.
        if (Problem::$strict && !count((array)$prefs)) {
            $prefs = new \stdClass();
        }
        return [
            'prefs' => $prefs,
            'msg' => _('success')
        ];
    }
    /**
     * The permission that governs GLOBAL saved filters.
     *
     * Private filters, and filters shared with named people, need no
     * permission at all: they reach only the person who made them and the
     * people they named, and the route derives the actor from the session.
     * A GLOBAL filter puts an entry in EVERY user's picker on that grid, so
     * it is the one operation that is an administrative act.
     *
     * @param string $action create, edit or delete.
     *
     * @return bool
     */
    private static function _mayManageGlobalFilters($action)
    {
        return Authorization::can('savedfilter.' . $action);
    }
    /**
     * Lists the caller's saved filters for one grid, or saves one.
     *
     * @return array
     */
    public static function savedfilters()
    {
        $userID = (int)self::$FOGUser->get('id');
        if ($userID < 1) {
            // Same fail-closed stance as userpref(): unreachable, because the
            // router authenticates first, but acting as user 0 would pool
            // every anonymous write into one shared pile.
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_UNAUTHORIZED,
                json_encode(['error' => _('No user in session')])
            );
        }
        $manager = new SavedFilterManager();
        $method = strtoupper(self::$reqmethod ?: 'GET');
        if ('GET' === $method) {
            return [
                'table' => (string)filter_input(INPUT_GET, 'table'),
                'filters' => $manager->listFor(
                    $userID,
                    (string)filter_input(INPUT_GET, 'table')
                ),
                // So the client knows whether to offer the "everyone" option
                // at all, rather than offering it and failing on save.
                'mayShareGlobally' => self::_mayManageGlobalFilters('create'),
                'msg' => _('success')
            ];
        }
        $body = RouteRequest::_jsonBody();
        $global = !empty($body['global']);
        list($ok, $error, $status) = $manager->store(
            $userID,
            (string)($body['table'] ?? ''),
            (string)($body['name'] ?? ''),
            (string)($body['value'] ?? ''),
            $global,
            self::_mayManageGlobalFilters('create')
        ) + [2 => null];
        if (!$ok) {
            $code = null !== $status
                ? $status
                : ($global && !self::_mayManageGlobalFilters('create')
                    ? HTTPResponseCodes::HTTP_FORBIDDEN
                    : HTTPResponseCodes::HTTP_BAD_REQUEST);
            throw self::_filterProblem($code, $error, 'create');
        }
        return [
            'filters' => $manager->listFor(
                $userID,
                (string)($body['table'] ?? '')
            ),
            'msg' => _('success')
        ];
    }
    /**
     * Reads, renames, re-shares or deletes one saved filter.
     *
     * @param int $id the filter
     *
     * @return array
     */
    public static function savedfilter($id)
    {
        $userID = (int)self::$FOGUser->get('id');
        if ($userID < 1) {
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_UNAUTHORIZED,
                json_encode(['error' => _('No user in session')])
            );
        }
        $manager = new SavedFilterManager();
        $method = strtoupper(self::$reqmethod ?: 'GET');
        if ('GET' === $method) {
            $filter = $manager->fetch((int)$id, $userID);
            if (!$filter) {
                throw new RouteProblem(
                    HTTPResponseCodes::HTTP_NOT_FOUND,
                    json_encode(['error' => _('No such filter')])
                );
            }
            return [
                'id' => (int)$filter['sfID'],
                'name' => (string)$filter['sfName'],
                'value' => (string)($filter['sfValue'] ?? ''),
                'global' => null === $filter['sfUserID'],
                // null when the caller does not own it. Being shared WITH a
                // filter does not entitle you to see who else it went to.
                'shares' => $manager->shares(
                    (int)$id,
                    $userID,
                    self::_mayManageGlobalFilters('edit')
                ),
                'msg' => _('success')
            ];
        }
        if ('DELETE' === $method) {
            list($ok, $error, $status) = $manager->remove(
                (int)$id,
                $userID,
                self::_mayManageGlobalFilters('delete')
            ) + [2 => null];
            if (!$ok) {
                throw self::_filterDenied($error, $status, 'delete');
            }
            return ['id' => (int)$id, 'msg' => _('success')];
        }
        $body = RouteRequest::_jsonBody();
        $mayGlobal = self::_mayManageGlobalFilters('edit');
        // Before the rename: a refused request writes nothing.
        foreach ((array)($body['shares'] ?? []) as $kind => $ids) {
            RouteFieldPolicy::assertListSize('shares.' . $kind, $ids);
        }
        // A PUT may carry either half, or both. Absent is not empty: a body
        // with no `shares` key must leave the share list alone, while one
        // carrying an empty list means "shared with nobody" and has to clear
        // it. Reading them the same way would make renaming a filter silently
        // unshare it.
        if (array_key_exists('name', $body)) {
            list($ok, $error, $status) = $manager->rename(
                (int)$id,
                $userID,
                (string)$body['name'],
                $mayGlobal
            ) + [2 => null];
            if (!$ok) {
                throw self::_filterDenied($error, $status, 'edit');
            }
        }
        if (array_key_exists('shares', $body)) {
            list($ok, $error, $status) = $manager->setShares(
                (int)$id,
                $userID,
                (array)$body['shares'],
                $mayGlobal
            ) + [2 => null];
            if (!$ok) {
                throw self::_filterDenied($error, $status, 'edit');
            }
        }
        return ['id' => (int)$id, 'msg' => _('success')];
    }
    /**
     * The users, groups and roles a filter can be shared with.
     *
     * Each section is gated on that entity's own view permission and omitted
     * entirely when the caller lacks it, so this route can disclose nothing
     * they could not already list through /user, /usergroup or /role. A
     * caller who holds none of the three gets three empty lists and can still
     * save private filters -- there is simply nobody they may name. The users
     * and groups are only those of the caller's sites (#3414).
     *
     * @return array
     */
    public static function savedfiltertargets()
    {
        $sets = [
            'users' => ['users', 'uId', 'uName'],
            'groups' => ['userGroups', 'ugID', 'ugName'],
            'roles' => ['roles', 'rID', 'rName']
        ];
        $out = [];
        foreach ($sets as $key => $spec) {
            list($table, $idCol, $nameCol) = $spec;
            $out[$key] = [];
            if (!Authorization::can(SavedFilterManager::TARGET_PERMISSIONS[$key])) {
                continue;
            }
            $where = SavedFilterManager::targetWhere($key, $table, $idCol);
            $rows = self::$DB
                ->query(
                    sprintf(
                        'SELECT `%s`, `%s` FROM `%s`%s ORDER BY `%s` ASC',
                        $idCol,
                        $nameCol,
                        $table,
                        null === $where ? '' : ' WHERE ' . $where,
                        $nameCol
                    )
                )
                ->fetch('', 'fetch_all')
                ->get();
            // get() is false on a failed query; (array)false is [false], a
            // phantom id-0 row. `?: []` reads it as no rows.
            foreach (($rows ?: []) as $row) {
                $out[$key][] = [
                    'id' => (int)$row[$idCol],
                    'name' => (string)$row[$nameCol]
                ];
            }
        }
        return $out + ['msg' => _('success')];
    }
    /**
     * The answer for a refused filter mutation.
     *
     * 404 and 403 say different things and the manager already decided which:
     * "no such filter" covers both a row that is absent and one belonging to
     * somebody else, deliberately, so that an id cannot be used to probe for
     * other people's filters. Only the global case is a true 403, and it is
     * safe to admit because the filter is visible to the caller anyway.
     *
     * @param string   $error  the manager's message
     * @param int|null $status the manager's status, or null to derive it
     * @param string   $action create, edit or delete, for the scope header
     *
     * @return RouteProblem
     */
    private static function _filterDenied($error, $status, $action)
    {
        $code = null !== $status ? $status : (false === stripos($error, 'everyone')
            ? HTTPResponseCodes::HTTP_NOT_FOUND
            : HTTPResponseCodes::HTTP_FORBIDDEN);

        return self::_filterProblem($code, $error, $action);
    }
    /**
     * A saved filter refusal. A 403 a token's scope list caused names the
     * scope (row 75).
     *
     * @param int    $code   the status
     * @param string $error  the manager's message
     * @param string $action create, edit or delete
     *
     * @return RouteProblem
     */
    private static function _filterProblem($code, $error, $action)
    {
        $problem = new RouteProblem($code, json_encode(['error' => $error]));
        if (HTTPResponseCodes::HTTP_FORBIDDEN === (int)$code) {
            $problem->withMissedScope(
                Authorization::scopeMissFor('savedfilter.' . $action)
            );
        }
        return $problem;
    }
    /**
     * Reads, writes or clears one preference of the calling user's.
     *
     * The user is taken from the session and never from the request, so
     * there is no addressable way to reach another user's row -- which is
     * why the route needs no permission beyond authentication, the same
     * shape as whoami.
     *
     * The value is stored uninterpreted; only the language and the date and
     * time format are checked. Most values are read only by the browser code
     * that wrote them, so parsing them here would couple the server to a
     * client library's internals. The server reads "display.*", "notice.*" and
     * "menu.closed" where it uses them, and treats a bad value as no value.
     * The value is bounded instead: an oversized value is refused rather than
     * truncated, because a truncated saved state is indistinguishable from a
     * corrupt one at the point it is read back.
     *
     * @param string $key the preference key
     *
     * @return array
     */
    public static function userpref($key)
    {
        // The router matches the path as it was sent, so the key arrives
        // percent-encoded. A slash arrives as it is: Apache refuses %2F.
        $key = trim(rawurldecode((string)$key));
        if (!preg_match('//u', $key)) {
            // No stored key holds such a byte, and JSON cannot send it back.
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                json_encode(['error' => _('Preference key or value is not storable')])
            );
        }
        $userID = (int)self::$FOGUser->get('id');
        if ($userID < 1) {
            // Belt and braces: the router authenticates before dispatching,
            // so this is unreachable. Storing against user 0 if it ever were
            // reachable would make one shared pile of preferences visible to
            // everybody, so it fails closed rather than defaulting.
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_UNAUTHORIZED,
                json_encode(['error' => _('No user in session')])
            );
        }
        $method = strtoupper(self::$reqmethod ?: 'GET');
        if ($method === 'GET') {
            return [
                'key' => $key,
                'value' => (new UserPrefManager())
                    ->fetch($userID, $key),
                'msg' => _('success')
            ];
        }
        $value = '';
        if ($method !== 'DELETE') {
            // Accept both spellings a browser might send: a JSON body, which
            // is what fetch() sends by default, and a form field, which is
            // what jQuery sends.
            //
            // ABSENT AND EMPTY ARE NOT THE SAME THING. An empty value is the
            // documented way to clear a preference, so a request that carries
            // no value at all must not be read as one: PHP populates $_POST
            // only for a form-encoded POST, so a form-encoded PUT arrives with
            // nothing in either spelling and would otherwise DELETE the
            // preference it was sent to update, and answer 200 having done it.
            $supplied = false;
            $body = file_get_contents('php://input');
            $decoded = json_decode((string)$body, true);
            if (is_array($decoded) && array_key_exists('value', $decoded)) {
                $value = (string)$decoded['value'];
                $supplied = true;
            } elseif (null !== filter_input(INPUT_POST, 'value')) {
                $value = (string)filter_input(INPUT_POST, 'value');
                $supplied = true;
            }
            if (!$supplied) {
                throw new RouteProblem(
                    HTTPResponseCodes::HTTP_BAD_REQUEST,
                    json_encode(
                        ['error' => _('No value supplied; use DELETE to clear')]
                    )
                );
            }
        }
        // The language preference must name a language FOG offers. Any other
        // code would be stored and then quietly shown as English.
        $isLanguage = (User::LANGUAGE_PREF === $key);
        if ($isLanguage
            && '' !== $value
            && !array_key_exists($value, \Initiator::LANGUAGES)
        ) {
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                json_encode(['error' => _('Unknown language')])
            );
        }
        // Same stance for the date and time format: an unknown key would be
        // stored and then quietly ignored.
        if (self::TIME_FORMAT_PREF === $key
            && '' !== $value
            && self::TIME_FORMAT_AUTO !== $value
            && !isset(self::TIME_FORMATS[$value])
        ) {
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                json_encode(['error' => _('Unknown date and time format')])
            );
        }
        if (!(new UserPrefManager())->store($userID, $key, $value)) {
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_BAD_REQUEST,
                json_encode(
                    ['error' => _('Preference key or value is not storable')]
                )
            );
        }
        // Into the session now, so the reload after Save is already in the
        // new language. Cleared means the install default again.
        //
        // Not while impersonating: the preference was stored for the
        // TARGET, but the session is the administrator's, and it would keep
        // the target's language after the impersonation ends.
        if ($isLanguage && Identity::impersonatedUserID() < 1) {
            self::$FOGUser->applyLanguagePref();
        }
        return [
            'key' => $key,
            'msg' => _('success')
        ];
    }
}
