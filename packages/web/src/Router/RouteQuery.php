<?php
/**
 * Query handling for the list and search routes: filters, operators, sort keys, cursors and the scope SQL.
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
use FOG\Auth\SiteScope;
use FOG\Base\FOGBase;
use FOG\Base\FOGManagerController;
use FOG\Db\DatabaseManager;
use FOG\Items\Host;
use FOG\Items\MulticastSession;
use FOG\Items\User;

/**
 * Query handling for the list and search routes: filters, operators, sort keys, cursors and the scope SQL.
 *
 * @category Route
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class RouteQuery extends FOGBase
{
    /**
     * The longest v2 cursor, in bytes: a cursor and the 16 bytes of its HMAC,
     * which are 22 in base64.
     */
    const SEALED_CURSOR_MAX = Route::CURSOR_MAX_BYTES + 22;
    /**
     * Just ensures the where items are consistent for later use
     *
     * A STRING argument is request-supplied (the `[*:whereItems]` URL
     * segment), so its values get the caller-facing wildcard convenience --
     * see expandSearchWildcards(). An ARRAY argument came from PHP code and
     * is left exactly as passed, so a value is matched literally.
     *
     * A STRING argument is also the only way an arbitrary filter key can
     * reach _buildSql: parse_str() takes whatever the URL segment spells.
     * Pass $class to have those keys checked against the class before they
     * get that far, so a caller is told its filter key is wrong instead of
     * silently receiving a match-nothing result. The JSON search body needs
     * no such check -- getsearchbody() already intersects with the class's
     * own fields. Internal callers pass arrays and are not validated here;
     * a bad key from PHP code is a programming error, handled in _buildSql.
     *
     * A caller may also send the same string as `?filter=`, which is the
     * only form a generated client can use. OpenAPI cannot mark a PATH
     * parameter optional, so documenting the trailing segment would mean a
     * second path per operation per class -- 204 of them -- and every
     * generator would emit a separate operation for each. A query parameter
     * documents as one optional argument on the operation that already
     * exists. The segment keeps working and still wins when both are sent;
     * nothing that relied on it changes. Encoding: both forms take the same
     * bytes. Encode a value that holds & = % or +, then encode the whole
     * string. PHP decodes `?filter=` once; the raw path segment is decoded
     * once in handleWhereItems() to match.
     *
     * @param string|array $whereItems The test item.
     * @param string       $class      Class to validate request keys against.
     * @return array $whereItems The normalized structure
     */
    /**
     * ?filter= belonging to the route currently being dispatched.
     *
     * Null except between runMatches() capturing it and the route handler
     * consuming it. See handleWhereItems() for why it is not simply read
     * from the query string at the point of use.
     *
     * @var string|null
     */
    private static $_requestFilter = null;
    /**
     * The routed classes whose rows describe one host. A row of a temporary
     * maintenance host is hidden as the host is (#3146). Its tasks stay in
     * the lists: an administrator cancels them there.
     */
    const HOST_DETAIL_CLASSES = ['macaddressassociation', 'inventory'];
    /**
     * Records the dispatched route's ?filter=, if it takes one.
     *
     * Named routes only, so a filter cannot be smuggled into a route that
     * does not advertise one -- search in particular, which builds its own
     * where clause and would otherwise be overridable from the request.
     *
     * @param string $routeName The matched route's name.
     *
     * @return void
     */
    public static function captureRequestFilter($routeName)
    {
        self::$_requestFilter = null;
        if (!in_array($routeName, ['list', 'count', 'names', 'ids'], true)) {
            return;
        }
        $filter = RouteRequest::queryParam('filter');
        if (null !== $filter && '' !== $filter) {
            self::$_requestFilter = $filter;
        }
    }
    /**
     * Returns the captured filter and clears it.
     *
     * @return string|null
     */
    public static function takeRequestFilter()
    {
        $filter = self::$_requestFilter;
        self::$_requestFilter = null;
        return $filter;
    }
    /**
     * The site boundary on a row's stored owner, as SQL, or null (#2719).
     *
     * A row that names a host, group, user, user group or task (by the
     * same field map the write checks use, REFERENCE_SCOPE_FIELDS and
     * _referenceNode()) is visible only when that object is in the caller's
     * scope. A row whose host is one hop away (HOST_HOP_FIELDS) is judged by
     * its job's or task's host. A class that is itself a site-scoped node
     * already carries its own boundary and is left alone. An unset
     * reference (NULL or 0) names nothing and does not hide the row. A
     * group scheduled task keeps its group's id in hostID, so that column
     * is judged by the row's isGroupTask flag. When a row stores a host, the
     * host decides, and its task counts only when the host is unset: a task
     * can go while its host stays. A row of the acting person is theirs: only
     * a stored host can hide it, because a person who reaches a site through
     * a role or a user group is in no site's user list. Both are rules for
     * reads. A write is judged by every reference.
     *
     * A multicast session has its own rule (#3535), and so has an agent
     * request (_enrollmentScopeWhere()). An audit or a history row follows its
     * subject (_subjectScopeWhere()).
     *
     * @param string $classname The lowercased class name.
     * @param array  $classVars The class's field definitions.
     * @param string $table     The table to qualify columns with. Always
     *                          qualified: a hop subquery would otherwise
     *                          bind a bare column to its own table.
     * @param bool   $write     True for the rows a write changes.
     *
     * @return string|null the WHERE fragment, or null for no boundary
     */
    public static function _ownerScopeWhere($classname, $classVars, $table, $write = false)
    {
        if (SiteScope::isScopedNode($classname)) {
            return null;
        }
        if ('multicastsession' === $classname) {
            return MulticastSession::scopeWhere();
        }
        if (in_array($classname, Route::SUBJECT_ROW_CLASSES, true)) {
            return self::_subjectScopeWhere($classname, $classVars, $table);
        }
        if ('agentenrollment' === $classname) {
            return self::_enrollmentScopeWhere($classVars, $table);
        }
        $fields = (array)($classVars['databaseFields'] ?? []);
        $col = function ($column) use ($table) {
            return sprintf('`%s`.`%s`', $table, $column);
        };
        // NULL or 0 names nothing; otherwise the scope decides.
        $ref = function ($node, $expr) {
            $where = Authorization::scopedObjectWhere($node, $expr);
            if (null === $where) {
                return null;
            }
            return sprintf('(%1$s IS NULL OR %1$s = 0 OR %2$s)', $expr, $where);
        };
        $parts = [];
        $others = [];
        $own = null;
        foreach ($fields as $key => $column) {
            if ('scheduledtask' === $classname && 'hostID' === $key) {
                $flag = $col($fields['isGroupTask'] ?? 'stIsGroup');
                $asGroup = $ref('group', $col($column));
                $asHost = $ref('host', $col($column));
                if (null !== $asGroup || null !== $asHost) {
                    $parts[] = sprintf(
                        '((%1$s = 1 AND %2$s) OR (%1$s <> 1 AND %3$s))',
                        $flag,
                        $asGroup ?? '1=1',
                        $asHost ?? '1=1'
                    );
                }
                continue;
            }
            $node = RouteEntityWrite::_referenceNode($classname, $key, (object)[]);
            // An image does not own the row.
            if (null === $node || 'image' === $node) {
                continue;
            }
            $part = $ref($node, $col($column));
            if (null === $part) {
                continue;
            }
            if ('host' === $node) {
                $parts[] = $part;
                continue;
            }
            if ('task' === $node && isset($fields['hostID']) && !$write) {
                $part = sprintf('(%s > 0 OR %s)', $col($fields['hostID']), $part);
            }
            if ('user' === $node && !$write) {
                $own = sprintf('%s = %d', $col($column), self::_actingUserID());
            }
            $others[] = $part;
        }
        if (null !== $own) {
            $others = [sprintf('(%s OR (%s))', $own, implode(' AND ', $others))];
        }
        $parts = array_merge($parts, $others);
        $hop = Route::HOST_HOP_FIELDS[$classname] ?? null;
        if (null !== $hop && isset($fields[$hop[0]])) {
            $owner = RouteRead::_classVars($hop[1]);
            $part = $ref(
                'host',
                sprintf(
                    '(SELECT `%s` FROM `%s` WHERE `%s` = %s)',
                    $owner['databaseFields']['hostID'],
                    $owner['databaseTable'],
                    $owner['databaseFields']['id'],
                    $col($fields[$hop[0]])
                )
            );
            if (null !== $part) {
                $parts[] = $part;
            }
        }
        // Reads only: a bulk write asks for each of its rows to match, and a
        // row that is gone would then refuse a write that passes today.
        if (!$write && in_array($classname, self::HOST_DETAIL_CLASSES, true)) {
            $regular = Host::regularHostWhere($col($fields['hostID']));
            if (null !== $regular) {
                $parts[] = sprintf('(%s IS NULL OR %s)', $col($fields['hostID']), $regular);
            }
        }
        return count($parts) ? implode(' AND ', $parts) : null;
    }
    /**
     * The site rule of an agent's request for a certificate (#4519).
     *
     * The host of a request decides. A request with no host names machines
     * only by the MACs the agent sent, so it is of the caller's sites when a
     * host there holds one of them and no host outside does.
     *
     * @param array  $classVars The class's field definitions.
     * @param string $table     The table to qualify columns with.
     *
     * @return string|null The fragment in parentheses, or null for no limit.
     */
    private static function _enrollmentScopeWhere($classVars, $table)
    {
        $fields = $classVars['databaseFields'];
        $host = sprintf('`%s`.`%s`', $table, $fields['hostID']);
        $where = Authorization::scopedObjectWhere('host', $host);
        if (null === $where) {
            return null;
        }
        $ids = self::_ownUnboundEnrollments($classVars);
        return sprintf(
            '((%1$s > 0 AND %2$s) OR ((%1$s IS NULL OR %1$s = 0) AND %3$s))',
            $host,
            $where,
            count($ids) > 0
                ? sprintf('`%s`.`%s` IN (%s)', $table, $fields['id'], implode(',', $ids))
                : '1=0'
        );
    }
    /**
     * The requests with no host that are of the limited caller's sites.
     *
     * The MACs are inside the identity JSON, which the oldest supported
     * MariaDB cannot join to a table. So the rows are read in blocks, with one
     * query for the owners of all MACs of a block. A MAC counts for its host
     * also while it waits for approval. A read that fails answers no request.
     *
     * Anyone can send a request to the enroll route, so a large one is of no
     * site: a text over RouteAgent::ENROLLMENT_TEXT, or more MACs than
     * enrollment takes. Only the ids are kept from one block to the next.
     *
     * @param array $classVars The class's field definitions.
     *
     * @return int[] The request ids.
     */
    private static function _ownUnboundEnrollments($classVars)
    {
        $fields = $classVars['databaseFields'];
        $owner = RouteRead::_classVars('macaddressassociation');
        $column = $owner['databaseFields']['hostID'];
        $own = Authorization::scopedObjectWhere(
            'host',
            sprintf('`%s`.`%s`', $owner['databaseTable'], $column)
        );
        $block = 250;
        $last = 0;
        $ids = [];
        do {
            $rows = RouteRead::_rowsOrNull(
                sprintf(
                    'SELECT `%1$s` AS `id`, `%2$s` AS `identity` FROM `%3$s`'
                    . ' WHERE (`%4$s` IS NULL OR `%4$s` = 0) AND `%1$s` > %5$d'
                    . ' AND LENGTH(`%2$s`) <= %7$d'
                    . ' ORDER BY `%1$s` LIMIT %6$d',
                    $fields['id'],
                    $fields['identity'],
                    $classVars['databaseTable'],
                    $fields['hostID'],
                    $last,
                    $block,
                    RouteAgent::ENROLLMENT_TEXT
                )
            );
            if (null === $rows) {
                return [];
            }
            // Request id => [MAC => null], and the MACs of the whole block.
            $requests = [];
            $macs = [];
            foreach ($rows as $row) {
                $last = (int)$row['id'];
                $identity = json_decode((string)$row['identity'], true);
                foreach (\FOG\Agent\MachineIdentity::sentMacs($identity['macs'] ?? []) ?? [] as $mac) {
                    $mac = \FOG\Agent\MachineIdentity::normalMac($mac);
                    if (null !== $mac) {
                        $requests[$last][$mac] = $macs[$mac] = null;
                    }
                }
            }
            if (count($macs) > 0) {
                $owners = RouteRead::_rowsOrNull(
                    sprintf(
                        'SELECT `%1$s` AS `mac`, (%2$s) AS `own` FROM `%3$s`'
                        . " WHERE `%4\$s` > 0 AND `%1\$s` IN ('%5\$s')",
                        $owner['databaseFields']['mac'],
                        $own ?? '1=0',
                        $owner['databaseTable'],
                        $column,
                        implode("','", array_keys($macs))
                    )
                );
                if (null === $owners) {
                    return [];
                }
                // MAC => whether its host is of the caller's sites.
                $held = [];
                foreach ($owners as $row) {
                    $held[strtolower($row['mac'])] = (bool)$row['own'];
                }
                foreach ($requests as $id => $sent) {
                    $hosts = array_intersect_key($held, $sent);
                    if (count($hosts) > 0 && !in_array(false, $hosts, true)) {
                        $ids[] = $id;
                    }
                }
            }
        } while (count($rows) === $block);
        return $ids;
    }
    /**
     * The site rule of an audit row, an audit change and a history row: each
     * follows its subject (#3414).
     *
     * A subject class that has an owner is judged by the rule of that class,
     * so the row is hidden when the subject is gone and its owner is unknown.
     * A class with no owner stays visible. A row that names no subject, such
     * as the header of a bulk action, or a subject that is deleted, is shown
     * to the person who made it. The user name decides: these tables store no
     * user id. A change also needs its audit row to be visible.
     *
     * NetworkAuditRows stores a DHCP reservation as a setting, so an audit row
     * of a netreservation.* event is judged as a reservation.
     *
     * @param string $classname One of SUBJECT_ROW_CLASSES.
     * @param array  $classVars The class's field definitions.
     * @param string $table     The table to qualify columns with.
     *
     * @return string|null The fragment in parentheses, or null for no limit.
     */
    private static function _subjectScopeWhere($classname, $classVars, $table)
    {
        // Nothing limits this person, so no class has a rule.
        if (Authorization::isUnrestricted()
            || (null === MulticastSession::limitedSites() && !MulticastSession::pluginLimitsHosts())
        ) {
            return null;
        }
        $fields = $classVars['databaseFields'];
        $type = sprintf('`%s`.`%s`', $table, $fields['subjectType']);
        $id = sprintf('`%s`.`%s`', $table, $fields['subjectID']);
        $audit = RouteRead::_classVars('auditlog');
        $change = 'auditchange' === $classname;
        $header = sprintf(
            '`%s`.`%s` = `%s`.`%s`',
            $audit['databaseTable'],
            $audit['databaseFields']['id'],
            $table,
            $fields['auditID'] ?? ''
        );
        // A field of the audit row; a change reads it from its header.
        $entry = static function ($field) use ($audit, $change, $header, $table) {
            $column = $audit['databaseFields'][$field];
            return $change
                ? sprintf('(SELECT `%s` FROM `%s` WHERE %s)', $column, $audit['databaseTable'], $header)
                : sprintf('`%s`.`%s`', $table, $column);
        };
        if ('history' !== $classname) {
            $type = sprintf(
                "(CASE WHEN %1\$s = 'setting' AND LEFT(%2\$s, 15) = 'netreservation.'"
                . " THEN 'networkreservation' ELSE %1\$s END)",
                $type,
                $entry('type')
            );
        }
        // A plugin adds its classes here, as it does for the API.
        $classes = Route::$validClasses;
        self::$HookManager->processEvent(
            'API_VALID_CLASSES',
            ['validClasses' => &$classes]
        );
        $classes = array_unique(
            array_map('strtolower', array_merge($classes, SiteScope::OWNED_CLASSES))
        );
        $known = ["''"];
        $rules = [];
        $gone = [sprintf("%1\$s IS NULL OR %1\$s = '' OR %2\$s IS NULL OR %2\$s = 0", $type, $id)];
        foreach (array_diff($classes, Route::SUBJECT_ROW_CLASSES) as $class) {
            if (!preg_match('/^\w+$/D', $class) || !class_exists(self::qualify($class))) {
                continue;
            }
            $vars = RouteRead::_classVars($class);
            $from = $vars['databaseTable'];
            $key = sprintf('`%s`.`%s`', $from, $vars['databaseFields']['id'] ?? 'id');
            if (SiteScope::isScopedNode($class)) {
                $rule = Authorization::scopedObjectWhere($class, $id);
                if (null !== $rule && 'user' === $class) {
                    // A person is in no site's user list when they reach the
                    // site through a role or a user group.
                    $rule = sprintf('(%s OR %s = %d)', $rule, $id, self::_actingUserID());
                }
            } else {
                $rule = self::_andWhere(
                    Authorization::scopedObjectWhere($class, $key),
                    self::_ownerScopeWhere($class, $vars, $from)
                );
                if (null !== $rule) {
                    $rule = sprintf('%s IN (SELECT %s FROM `%s` WHERE %s)', $id, $key, $from, $rule);
                }
            }
            if (null !== $rule) {
                $known[] = "'" . $class . "'";
                $rules[] = sprintf("(%s = '%s' AND (%s))", $type, $class, $rule);
                $gone[] = sprintf(
                    "(%s = '%s' AND NOT EXISTS (SELECT 1 FROM `%s` WHERE %s = %s))",
                    $type,
                    $class,
                    $from,
                    $key,
                    $id
                );
            }
        }
        if (count($rules) < 1) {
            return null;
        }
        $actor = 'history' === $classname
            ? sprintf('`%s`.`%s`', $table, $fields['createdBy'])
            : $entry('createdBy');
        array_unshift($rules, sprintf('%s NOT IN (%s)', $type, implode(', ', $known)));
        $rules[] = sprintf(
            '(%s = (SELECT `uName` FROM `users` WHERE `uId` = %d) AND (%s))',
            $actor,
            self::_actingUserID(),
            implode(' OR ', $gone)
        );
        $where = '(' . implode(' OR ', $rules) . ')';
        if ($change) {
            $where = sprintf(
                '(%s AND EXISTS (SELECT 1 FROM `%s` WHERE %s AND %s))',
                $where,
                $audit['databaseTable'],
                $header,
                self::_subjectScopeWhere('auditlog', $audit, $audit['databaseTable'])
            );
        }
        return $where;
    }
    /**
     * The id of the acting person, or -1 when there is none, which no row
     * holds.
     *
     * @return int
     */
    public static function _actingUserID()
    {
        return self::$FOGUser instanceof User && self::$FOGUser->isValid()
            ? (int)self::$FOGUser->get('id')
            : -1;
    }
    /**
     * Joins two optional WHERE fragments with AND; null means none.
     *
     * @param mixed       $first  A fragment, or null. listem() passes what
     *                            _buildSql() answers with $retWhere set.
     * @param string|null $second A fragment, or null.
     *
     * @return string|null
     */
    public static function _andWhere($first, $second)
    {
        if (null === $first || '' === $first) {
            return $second;
        }
        if (null === $second || '' === $second) {
            return $first;
        }
        return sprintf('(%s) AND (%s)', $first, $second);
    }
    /**
     * The two site rules of a class as one SQL fragment, or null for none:
     * the object's own site, and the site of the row's owner (#3414).
     *
     * @param ReadScope   $scope The scope of the read.
     * @param string      $class The class to read.
     * @param string|null $table The table to qualify columns with, or null
     *                           for the class's own table.
     * @param bool        $write True for the rows a write changes.
     *
     * @return string|null
     */
    public static function visibleWhere(ReadScope $scope, $class, $table = null, $write = false)
    {
        $classname = strtolower((string)$class);
        $classVars = RouteRead::_classVars($classname);
        $table = $table ?? $classVars['databaseTable'];
        $id = sprintf('`%s`.`%s`', $table, $classVars['databaseFields']['id']);
        $where = self::_andWhere(
            Authorization::scopedObjectWhere($classname, $id),
            $scope->ownerRuleOn()
                ? self::_ownerScopeWhere($classname, $classVars, $table, $write)
                : null
        );
        // Reports that use the shared site boundary still hide temporary
        // reservations, including from unscoped administrators.
        return !$write && 'host' === $classname
            ? self::_andWhere($where, Host::regularHostWhere($id)) : $where;
    }
    /**
     * Whether the caller may see and change every row a bulk action names.
     * See Route::assertRowsVisible().
     *
     * @param ReadScope $scope The scope of the read.
     * @param string    $class The class of the rows.
     * @param array     $ids   The ids the request names.
     *
     * @return bool
     */
    public static function rowsVisible(ReadScope $scope, $class, array $ids)
    {
        $where = self::visibleWhere($scope, $class, null, true);
        $rows = RouteEntityWrite::_positiveIds(array_filter($ids, 'is_scalar'));
        if (null !== $where || null !== Authorization::scopedObjectWhere('host', '0')) {
            $whole = array_filter(
                $ids,
                static function ($id) {
                    return RouteJoining::_isWholeId($id);
                }
            );
            if (count($whole) !== count($ids) || !self::_rowsMatch($class, $rows, $where)) {
                return false;
            }
        }
        $node = SiteScope::isScopedNode($class) ? $class : 'host';
        $objects = $node === $class ? $rows : RouteTasking::rowHostIDs($class, $rows);
        foreach ($objects as $id) {
            if (!Authorization::objectInScope($node, $id)) {
                return false;
            }
        }
        return true;
    }
    /**
     * Whether each id is a row of the class that meets the fragment. A failed
     * read answers no.
     *
     * @param string      $class The class of the rows.
     * @param int[]       $ids   The row ids, each once.
     * @param string|null $where The fragment, or null for none.
     *
     * @return bool
     */
    public static function _rowsMatch($class, array $ids, $where)
    {
        if (count($ids) < 1) {
            return false;
        }
        $classVars = RouteRead::_classVars($class);
        $res = self::$DB->query(
            sprintf(
                'SELECT COUNT(*) AS `cnt` FROM `%1$s` WHERE `%1$s`.`%2$s` IN (%3$s)%4$s',
                $classVars['databaseTable'],
                $classVars['databaseFields']['id'],
                implode(',', $ids),
                null === $where ? '' : ' AND (' . $where . ')'
            )
        );
        if (false !== $res->error) {
            return false;
        }
        $row = $res->fetch(\PDO::FETCH_ASSOC)->get();
        return is_array($row) && count($ids) === (int)($row['cnt'] ?? 0);
    }
    /**
     * Answers a single-row read or write of a row whose stored owner is
     * outside the caller's scope with 404 (#2719).
     *
     * The single-row form of _ownerScopeWhere(): the same fields, the same
     * hop, the same rule for a group scheduled task, and for a read the same
     * rules for the task of a row that stores a host and for a row of the
     * acting person. The same body _requireFound() sends for a missing row, so
     * a hidden row is not confirmed to exist. An unset reference names nothing.
     * A class that is itself a site-scoped node is already judged by the
     * dispatcher and is left alone.
     *
     * @param object $class     The loaded row.
     * @param string $classname The lowercased class name.
     * @param array  $classVars The class's field definitions.
     * @param bool   $write     True for a row a write changes.
     *
     * @return void
     */
    public static function _assertReadRowInScope($class, $classname, $classVars, $write = false)
    {
        // A setting belongs to the server, not to the object it names.
        if (SiteScope::isScopedNode($classname) || 'setting' === $classname) {
            return;
        }
        // These rules are SQL only, so the row is matched with the list's own.
        if (in_array($classname, ['multicastsession', 'agentenrollment'], true)
            || in_array($classname, Route::SUBJECT_ROW_CLASSES, true)
        ) {
            $where = self::_ownerScopeWhere(
                $classname,
                $classVars,
                $classVars['databaseTable'],
                $write
            );
            if (null !== $where
                && !self::_rowsMatch($classname, RouteEntityWrite::_positiveIds([$class->get('id')]), $where)
            ) {
                throw new RouteProblem(
                    HTTPResponseCodes::HTTP_NOT_FOUND,
                    Problem::notFound(Problem::entity())
                );
            }
            return;
        }
        $owners = [];
        $fields = (array)$classVars['databaseFields'];
        foreach (array_keys($fields) as $key) {
            $node = RouteEntityWrite::_referenceNode($classname, $key, (object)[], $class);
            // An image does not own the row.
            if (null !== $node && 'image' !== $node) {
                $owners[$node][] = $class->get($key);
            }
        }
        if (!$write && isset($fields['hostID']) && (int)$class->get('hostID') > 0) {
            unset($owners['task']);
        }
        if (!$write && self::_actingUserID() === (int)($owners['user'][0] ?? 0)) {
            $owners = array_intersect_key($owners, ['host' => 1]);
        }
        $hop = Route::HOST_HOP_FIELDS[$classname][0] ?? null;
        if (null !== $hop) {
            foreach (RouteEntityWrite::_hopHostIDs($classname, [$class->get($hop)]) as $id) {
                $owners['host'][] = $id;
            }
        }
        if (in_array($classname, self::HOST_DETAIL_CLASSES, true)
            && (new Host())->set('id', (int)$class->get('hostID'))->isMaintenanceOnly()
        ) {
            throw new RouteProblem(
                HTTPResponseCodes::HTTP_NOT_FOUND,
                Problem::notFound(Problem::entity())
            );
        }
        foreach ($owners as $node => $ids) {
            foreach (RouteEntityWrite::_positiveIds($ids) as $id) {
                if (!Authorization::objectInScope($node, $id)) {
                    throw new RouteProblem(
                        HTTPResponseCodes::HTTP_NOT_FOUND,
                        Problem::notFound(Problem::entity())
                    );
                }
            }
        }
    }
    /**
     * Normalizes a filter and checks its keys against the class.
     *
     * Takes the request's captured ?filter= when the caller passed none, parses
     * a string filter, and refuses unknown keys, secret fields and bad
     * operators with a 400.
     *
     * @param mixed       $whereItems What the caller filters on: false or an
     *                                empty array for none, a query string, or
     *                                an array. A string passed in is decoded
     *                                once here (the raw path segment). The
     *                                captured ?filter= is already decoded by
     *                                PHP, so it is not decoded again.
     * @param string|null $class      The class, for the key checks. Null skips
     *                                them.
     * @param bool        $resolved   True when the caller already took and
     *                                checked the request's filter, so this
     *                                pass must not take it again.
     *
     * @return mixed The normalized filter.
     */
    public static function handleWhereItems($whereItems, $class = null, $resolved = false)
    {
        // $resolved: the caller has already taken and validated the request's
        // filter, and this is a second pass over what it produced (_buildSql()
        // does that). Such a pass must never take the captured ?filter= --
        // it has no class to check the keys against.
        // ?filter= from the dispatched route, consumed once. Only when
        // there is NO filter already -- false from listem()'s default, or an
        // empty array from names()/ids(); a NON-EMPTY array is a filter built
        // in PHP and must never be replaceable from the request, because
        // search() hands its matched ids down this way.
        //
        // Consumed rather than read, and captured in runMatches() rather than
        // read from the query string here, because this helper is shared by
        // the routes and by a great deal of internal code that legitimately
        // passes no filter at all. Reading the request directly made every
        // one of those calls pick the caller's filter up -- including
        // getActivePlugins(), which lists `hookevent` during LoadGlobals
        // before any route has been dispatched, so ?filter=hostID=1 turned
        // the whole API into a 500 at boot. Taking it once means the
        // dispatched handler gets it and every nested call sees null.
        $fromQuery = false;
        if (!$resolved
            && (false === $whereItems || (is_array($whereItems) && count($whereItems) < 1))
        ) {
            $filter = self::takeRequestFilter();
            if (null !== $filter && '' !== $filter) {
                $whereItems = $filter;
                $fromQuery = true;
            }
        }
        if (is_string($whereItems)) {
            // A ?filter= value was already HTTP-decoded once when PHP read the
            // query string, so a second urldecode() would turn an encoded %XX,
            // & or = in a value into syntax. The trailing path segment arrives
            // raw, so it keeps its one decode here.
            parse_str($fromQuery ? $whereItems : urldecode($whereItems), $whereItems);

            // Process comma-separated values
            foreach ($whereItems as $key => $val) {
                // An array here is a[]=x or an operator map, a[gte]=x. A
                // comma inside an operator value stays a comma.
                if (is_string($val) && !empty($val) && strpos($val, ',') !== false) {
                    $whereItems[$key] = explode(',', $val);
                }
            }
            // v1: a plain or IN filter on a date column follows the operator
            // rule (zone required, converted to the storage zone). Taken out
            // before the wildcard expansion, which would turn the `+` of a
            // zone into `%`, and put back after it.
            $v1Dates = $class ? self::_v1PlainDateFilters($whereItems, $class) : [];
            $whereItems = self::expandSearchWildcards($whereItems);
            foreach ($v1Dates as $key => $converted) {
                $whereItems[$key] = $converted;
            }
            if ($class) {
                self::_assertFilterKeys($whereItems, $class);
            }
            self::_assertFilterOperators($whereItems, $class);
        }
        return $whereItems;
    }
    /**
     * Rejects request-supplied filter keys the class does not declare.
     *
     * Without this an unknown key reached _buildSql, which mapped it to an
     * empty column identifier and emitted `WHERE `` = :where_0`. The DB
     * rejected that outright, so /count and /list answered with a raw
     * SQLSTATE string and /ids and /names answered HTTP 200 with [] --
     * indistinguishable from "your filter matched nothing".
     *
     * Names the offending key deliberately: the caller is already
     * authenticated, and a filter error the caller cannot see the cause of
     * is the thing being fixed. Only the key is echoed, never the SQL.
     *
     * @param array  $whereItems The parsed request filters.
     * @param string $class      The class being queried.
     *
     * @return void
     */
    private static function _assertFilterKeys($whereItems, $class)
    {
        if (count($whereItems ?: []) < 1) {
            return;
        }
        RouteFieldPolicy::_assertNoSensitiveFilter($whereItems, $class);
        $valid = self::_queryableKeys($class);
        $unknown = array_diff(array_keys($whereItems), $valid);
        if (count($unknown) < 1) {
            return;
        }
        throw RouteProblem::unknownKeys(
            _('Unknown filter field(s) for %s: %s'),
            'request.unknown_filter',
            $class,
            $unknown,
            $valid
        );
    }
    /**
     * The filter operators and their SQL. The one place the mapping lives.
     * ne is <>, so SQL leaves out rows where the column is NULL.
     *
     * @var array
     */
    private static $_filterOps = [
        'gt' => '>',
        'gte' => '>=',
        'lt' => '<',
        'lte' => '<=',
        'ne' => '<>',
        'like' => 'LIKE'
    ];
    /**
     * Whether one filter value is an operator map, a[gte]=x.
     *
     * parse_str turns that into ['a' => ['gte' => 'x']]. A list (a[]=x, or a
     * comma) has only numeric keys and stays on the IN path.
     *
     * @param mixed $value One value of the parsed filter.
     *
     * @return bool
     */
    private static function _isOperatorMap($value)
    {
        if (!is_array($value)) {
            return false;
        }
        foreach (array_keys($value) as $key) {
            if (is_string($key)) {
                return true;
            }
        }
        return false;
    }
    /**
     * Refuses a malformed operator map in a request filter.
     *
     * Unknown operator, an empty value, or an array value is 400
     * validation.invalid, naming the key and the operator. On a date column
     * (datetime, timestamp, date in the schema manifest) every value must be
     * Y-m-d or Y-m-d H:i:s exactly. Runs before any SQL. Keys are already
     * checked by _assertFilterKeys().
     *
     * @param array       $whereItems The parsed request filters.
     * @param string|null $class      The class being queried, for the types.
     *
     * @return void
     */
    private static function _assertFilterOperators($whereItems, $class)
    {
        foreach ((array)$whereItems as $key => $value) {
            if (!self::_isOperatorMap($value)) {
                continue;
            }
            $dateColumn = false;
            $definition = '';
            if ($class) {
                $classVars = RouteRead::_classVars($class);
                $column = $classVars['databaseFields'][$key] ?? '';
                $definition = self::columnType($classVars['databaseTable'], $column);
                $dateColumn = 1 === preg_match(
                    '/^(datetime|timestamp|date)\b/i',
                    $definition
                );
            }
            foreach ($value as $op => $operand) {
                $problem = '';
                if (!is_string($op) || !isset(self::$_filterOps[$op])) {
                    $problem = sprintf(
                        _('Unknown filter operator %s on %s. Use gt, gte, lt, lte, ne or like.'),
                        (string)$op,
                        $key
                    );
                } elseif (!is_string($operand) || '' === trim($operand)) {
                    $problem = sprintf(
                        _('The %s operator on %s needs one non-empty value.'),
                        $op,
                        $key
                    );
                } elseif ($dateColumn && Problem::$strict) {
                    // v1 (ADR 0050 section 9): a date and time takes RFC 3339
                    // with a zone, a date column takes Y-m-d.
                    list($accepted) = V1Shape::operandIn(
                        $operand,
                        $definition,
                        RoutePrefixShim::_v1Context()
                    );
                    if (!$accepted) {
                        $problem = V1Shape::DATE === V1Shape::kind($definition)
                            ? sprintf(
                                _('The %s operator on %s needs a date as Y-m-d.'),
                                $op,
                                $key
                            )
                            : sprintf(
                                _('The %s operator on %s needs a date and time with a zone, for example 2026-12-12T14:03:00Z.'),
                                $op,
                                $key
                            );
                    }
                } elseif ($dateColumn && !self::_validFilterDate($operand)) {
                    $problem = sprintf(
                        _('The %s operator on %s needs a date as Y-m-d or Y-m-d H:i:s.'),
                        $op,
                        $key
                    );
                }
                if ('' !== $problem) {
                    throw RouteProblem::invalid($problem);
                }
            }
        }
    }
    /**
     * Checks and converts the plain and IN filters on date columns (v1 only).
     *
     * A datetime or timestamp operand needs a zone and is converted to the
     * column's storage zone; a date column takes Y-m-d. A bad operand is 422
     * validation.invalid, as for the operator maps. Off v1 it does nothing,
     * so the unversioned filter is unchanged.
     *
     * @param array  $whereItems The parsed request filters.
     * @param string $class      The class being queried.
     *
     * @return array The converted values by key, for the date columns only.
     */
    private static function _v1PlainDateFilters($whereItems, $class)
    {
        $converted = [];
        if (!Problem::$strict) {
            return $converted;
        }
        $classVars = RouteRead::_classVars($class);
        foreach ((array)$whereItems as $key => $value) {
            if (self::_isOperatorMap($value)) {
                continue;
            }
            $column = $classVars['databaseFields'][$key] ?? '';
            $definition = self::columnType($classVars['databaseTable'], $column);
            if (1 !== preg_match('/^(datetime|timestamp|date)\b/i', $definition)) {
                continue;
            }
            $operands = is_array($value) ? $value : [$value];
            $out = [];
            foreach ($operands as $idx => $operand) {
                list($accepted, $stored) = is_string($operand)
                    ? V1Shape::operandIn($operand, $definition, RoutePrefixShim::_v1Context())
                    : [false, $operand];
                if (!$accepted) {
                    throw RouteProblem::invalid(
                        V1Shape::DATE === V1Shape::kind($definition)
                            ? sprintf(
                                _('The filter on %s needs a date as Y-m-d.'),
                                $key
                            )
                            : sprintf(
                                _('The filter on %s needs a date and time with a zone, for example 2026-12-12T14:03:00Z.'),
                                $key
                            )
                    );
                }
                $out[$idx] = $stored;
            }
            $converted[$key] = is_array($value) ? $out : $out[0];
        }
        return $converted;
    }
    /**
     * Whether a value is exactly Y-m-d or Y-m-d H:i:s, and a real date.
     *
     * @param string $value The operand.
     *
     * @return bool
     */
    private static function _validFilterDate($value)
    {
        foreach (['!Y-m-d', '!Y-m-d H:i:s'] as $format) {
            $date = \DateTime::createFromFormat($format, $value);
            if (false !== $date
                && $date->format(substr($format, 1)) === $value
            ) {
                return true;
            }
        }
        return false;
    }
    /**
     * Separates the plain filters from the operator maps.
     *
     * @param mixed $whereItems The normalized filter.
     *
     * @return array [plain filters, operator maps]
     */
    public static function _splitOperatorItems($whereItems)
    {
        $plain = $whereItems;
        $ops = [];
        if (is_array($whereItems)) {
            foreach ($whereItems as $key => $value) {
                if (self::_isOperatorMap($value)) {
                    $ops[$key] = $value;
                    unset($plain[$key]);
                }
            }
        }
        return [$plain, $ops];
    }
    /**
     * Compiles operator maps to one AND-ed clause with bound values.
     *
     * Values go through FOGManagerController::bind(), so they reach the
     * database as :binding_N and never appear in the SQL text. Column and
     * table come from the class's own databaseFields, never the request.
     * The caller passes the result to complex() as part of $whereResult and
     * $bindings as its $seedBindings.
     *
     * @param array $classVars The class's reflected variables.
     * @param array $ops       Operator maps by friendly key, validated.
     * @param array $bindings  Out: the bindings made.
     *
     * @return string the clause, or '' for none
     */
    public static function _operatorWhere($classVars, $ops, &$bindings)
    {
        // Made on a copy and committed only with the clause that uses them: a
        // binding with no placeholder in the SQL is HY093 on a real server.
        $local = $bindings;
        $parts = [];
        foreach ($ops as $key => $map) {
            $column = $classVars['databaseFields'][$key] ?? '';
            if (1 !== preg_match('/^[A-Za-z0-9_]+$/', (string)$column)) {
                // Not a declared field: match nothing rather than drop it.
                return '1=0';
            }
            // Another value than the column holds: RouteFieldPolicy::SHOWN_SQL.
            $target = $classVars['shownSql'][$key]
                ?? sprintf('`%s`.`%s`', $classVars['databaseTable'], $column);
            foreach ($map as $op => $operand) {
                // Only V2Handler makes these two: _assertFilterOperators()
                // refuses them in a v1 request. One v2 value can have more
                // than one stored text, and NULL reads as the empty one.
                if ('in' === $op || 'notIn' === $op) {
                    $marks = [];
                    foreach ($operand as $text) {
                        $marks[] = FOGManagerController::bind($local, $text, \PDO::PARAM_STR);
                    }
                    $parts[] = sprintf(
                        "IFNULL(%s, '') %s (%s)",
                        $target,
                        'in' === $op ? 'IN' : 'NOT IN',
                        implode(', ', $marks)
                    );
                    continue;
                }
                if ('like' === $op) {
                    $operand = str_replace('*', '%', $operand);
                }
                // v1: a date and time was checked to be RFC 3339 with a zone
                // (_assertFilterOperators()); it is compared as stored.
                if (Problem::$strict) {
                    list(, $operand) = V1Shape::operandIn(
                        $operand,
                        self::columnType($classVars['databaseTable'], $column),
                        RoutePrefixShim::_v1Context()
                    );
                }
                $parts[] = sprintf(
                    '%s %s %s',
                    $target,
                    self::$_filterOps[$op],
                    FOGManagerController::bind($local, $operand, \PDO::PARAM_STR)
                );
            }
        }
        $bindings = $local;
        return implode(' AND ', $parts);
    }
    /**
     * Refuses an operator map on a route that cannot bind it.
     *
     * names() and ids() build their SQL with _buildSql() and its own
     * placeholders. Operators are compiled in one place only
     * (_operatorWhere()), so these routes refuse them.
     *
     * @param mixed $whereItems The normalized filter.
     *
     * @return void
     */
    public static function _refuseOperators($whereItems)
    {
        foreach ((array)$whereItems as $key => $value) {
            if (self::_isOperatorMap($value)) {
                throw RouteProblem::invalid(
                    sprintf(
                        _('Filter operators on %s are not supported on this route. Use the list or count route.'),
                        $key
                    )
                );
            }
        }
    }
    /**
     * The friendly field names a request may name in filter, sort and fields.
     *
     * Blocked fields are dropped from the advertised list as well as
     * refused -- an error that names them as valid alternatives would be
     * telling the caller to retry with the one thing this refuses. One
     * function for all three, so a secret field is equally unknown to each.
     *
     * @param string $class The class being queried.
     *
     * @return array friendly field names
     */
    private static function _queryableKeys($class)
    {
        $classVars = RouteRead::_classVars($class);
        return array_values(
            array_diff(
                array_keys((array)$classVars['databaseFields']),
                RouteFieldPolicy::unfilterableFields($class)
            )
        );
    }
    /**
     * Validates a comma list of field names from the request.
     *
     * Used by ?sort= (signed, a leading '-' means descending) and ?fields=
     * (unsigned). An unknown name answers 400 validation.unknown_field with
     * the valid list, which the versioned prefix turns into 422. Empty items
     * are ignored. Nothing is read from the database before this runs.
     *
     * @param string $raw    The raw parameter value.
     * @param string $class  The class being queried.
     * @param bool   $signed Whether a leading '-' is a direction.
     *
     * @return array list of ['key' => friendly name, 'desc' => bool]
     */
    public static function _checkedKeyList($raw, $class, $signed)
    {
        $valid = self::_queryableKeys($class);
        if ($signed) {
            // A sort key whose value is hidden for some rows would let a
            // caller re-sort to read what the response masks.
            $valid = array_values(
                array_diff($valid, RouteFieldPolicy::_hiddenValueFields($class))
            );
        } else {
            // The envelope plugins add to a row. Not a column, so it is
            // never a sort or filter key; a fields list may ask for it.
            $valid[] = 'pluginItems';
        }
        $items = [];
        $unknown = [];
        foreach (explode(',', (string)$raw) as $item) {
            $item = trim($item);
            if ('' === $item) {
                continue;
            }
            $desc = false;
            if ($signed && '-' === $item[0]) {
                $desc = true;
                $item = trim(substr($item, 1));
            }
            if (!in_array($item, $valid, true)) {
                $unknown[] = $item;
                continue;
            }
            $items[] = ['key' => $item, 'desc' => $desc];
        }
        if (count($unknown) > 0) {
            throw RouteProblem::unknownKeys(
                _('Unknown field(s) for %s: %s'),
                'validation.unknown_field',
                $class,
                $unknown,
                $valid
            );
        }
        return $items;
    }
    /**
     * The ORDER BY keys of ?sort=, as table, column and direction.
     *
     * Table and column come from the class's own databaseTable and
     * databaseFields, never from the request text. At most SORT_MAX_KEYS
     * keys, and no key twice (a and -a count as twice).
     *
     * @param string $class The class being listed.
     *
     * @return array|null list of ['table', 'column', 'dir'], or null if the
     *                    request has no sort
     */
    public static function _requestSort($class)
    {
        $raw = RouteRequest::queryParam('sort');
        if (null === $raw || '' === trim($raw)) {
            return null;
        }
        $items = self::_checkedKeyList($raw, $class, true);
        if (count($items) < 1) {
            return null;
        }
        $keys = array_column($items, 'key');
        if (count($items) > Route::SORT_MAX_KEYS
            || count(array_unique($keys)) !== count($keys)
        ) {
            throw RouteProblem::invalid(
                sprintf(
                    _('sort takes at most %d different fields'),
                    Route::SORT_MAX_KEYS
                )
            );
        }
        $classVars = RouteRead::_classVars($class);
        $sort = [];
        foreach ($items as $item) {
            $sort[] = [
                'key' => $item['key'],
                'table' => $classVars['databaseTable'],
                'column' => $classVars['databaseFields'][$item['key']],
                'dir' => $item['desc'] ? 'DESC' : 'ASC'
            ];
        }
        return $sort;
    }
    /**
     * Encodes a cursor: base64url, no padding, of a small JSON object.
     *
     * Not signed on v1 and the unversioned routes, which are frozen. It
     * carries only values a client could already filter on (plan P2-8). A
     * forged cursor can only start a page somewhere else in the caller's own
     * result. v2 signs it: see _cursorSeal().
     *
     * @param string $spec   The canonical sort spec, e.g. -createdTime,id.
     * @param array  $values The raw value of each sort key, the id last.
     * @param string $dir    'n' for the rows after, 'p' for the rows before.
     *
     * @return string
     */
    private static function _cursorEncode($spec, array $values, $dir)
    {
        $cursor = rtrim(
            strtr(
                base64_encode(
                    json_encode(
                        ['v' => 1, 's' => $spec, 'k' => array_values($values), 'd' => $dir],
                        JSON_UNESCAPED_UNICODE
                    )
                ),
                '+/',
                '-_'
            ),
            '='
        );
        // The decoder refuses a longer cursor, so never emit one.
        if (strlen($cursor) > Route::CURSOR_MAX_BYTES) {
            throw RouteProblem::invalid(
                _('The sort values are too long to make a cursor for this page.')
            );
        }
        return $cursor;
    }
    /**
     * Signs a v2 cursor: base64url, no padding, of a 16-byte HMAC and the JSON
     * of _cursorEncode().
     *
     * The HMAC also covers $bind: the class, the filter and the fields of the
     * list. The sort is in the JSON. So a cursor of one query is refused on
     * another one, where it would skip rows without a word.
     *
     * The key is derived from the per-install key of the entity tags. A new
     * key only ends the cursors that clients hold.
     *
     * @param string $cursor What _cursorEncode() answered.
     * @param string $bind   What the cursor belongs to.
     *
     * @return string
     */
    private static function _cursorSeal($cursor, $bind)
    {
        $json = (string)base64_decode(strtr($cursor, '-_', '+/'), true);

        return rtrim(strtr(base64_encode(self::_cursorMac($json, $bind) . $json), '+/', '-_'), '=');
    }
    /**
     * Checks the signature of a v2 cursor.
     *
     * @param string $raw  The cursor parameter.
     * @param string $bind What the cursor must belong to.
     *
     * @throws RouteProblem When it is not a cursor of this query.
     *
     * @return string The cursor as _cursorDecode() reads it.
     */
    private static function _cursorOpen($raw, $bind)
    {
        $whole = strlen($raw) > self::SEALED_CURSOR_MAX
            ? false
            : base64_decode(strtr($raw, '-_', '+/'), true);
        $json = substr((string)$whole, 16);
        if ('' === (string)$json || !hash_equals(self::_cursorMac($json, $bind), substr((string)$whole, 0, 16))) {
            throw RouteProblem::invalid(
                _('The cursor is not one of this list with the same filter, sort and fields.')
            );
        }

        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }
    /**
     * The 16-byte HMAC of a v2 cursor.
     *
     * @param string $json The JSON of the cursor.
     * @param string $bind What the cursor belongs to.
     *
     * @return string
     */
    private static function _cursorMac($json, $bind)
    {
        $key = hash_hmac('sha256', 'api cursor', ETag::lastingKey(), true);

        return substr(hash_hmac('sha256', hash('sha256', $bind) . $json, $key, true), 0, 16);
    }
    /**
     * Decodes a cursor strictly. Any defect is 400 validation.invalid.
     *
     * Checks the alphabet, that the base64 round-trips, that the JSON is an
     * object with exactly v, s, k and d, v is 1, s equals the request's
     * canonical sort spec, k has one scalar per sort key, and d is n or p.
     *
     * @param string $raw   The cursor parameter.
     * @param string $spec  The canonical sort spec of this request.
     * @param int    $count The number of sort keys, the id included.
     *
     * @return array ['k' => values, 'd' => 'n'|'p']
     */
    private static function _cursorDecode($raw, $spec, $count)
    {
        $bad = _('The cursor is not valid for this request.');
        if (strlen($raw) > Route::CURSOR_MAX_BYTES || 1 !== preg_match('/^[A-Za-z0-9_-]+$/', $raw)) {
            throw RouteProblem::invalid($bad);
        }
        $json = base64_decode(strtr($raw, '-_', '+/'), true);
        if (false === $json
            || rtrim(strtr(base64_encode($json), '+/', '-_'), '=') !== $raw
        ) {
            throw RouteProblem::invalid($bad);
        }
        $decoded = json_decode($json, true);
        $members = is_array($decoded) ? array_keys($decoded) : [];
        sort($members);
        if (['d', 'k', 's', 'v'] !== $members
            || 1 !== $decoded['v']
            || $spec !== $decoded['s']
            || !in_array($decoded['d'], ['n', 'p'], true)
            || !is_array($decoded['k'])
            || array_keys($decoded['k']) !== range(0, $count - 1)
        ) {
            throw RouteProblem::invalid($bad);
        }
        // The size of the whole cursor is capped above; a value has no cap of
        // its own.
        foreach ($decoded['k'] as $value) {
            if (!(is_int($value) || is_string($value))) {
                throw RouteProblem::invalid($bad);
            }
        }
        return ['k' => $decoded['k'], 'd' => $decoded['d']];
    }
    /**
     * A signed v2 cursor of a list that has no table (V2LiveList).
     *
     * @param string $spec   The canonical sort spec.
     * @param array  $values The value of each sort key.
     * @param string $dir    'n' or 'p'.
     * @param string $bind   What the cursor belongs to.
     *
     * @return string
     */
    public static function cursorMake($spec, array $values, $dir, $bind)
    {
        return self::_cursorSeal(self::_cursorEncode($spec, $values, $dir), $bind);
    }
    /**
     * Reads a cursor of cursorMake().
     *
     * @param string $raw   The cursor parameter.
     * @param string $spec  The canonical sort spec of the request.
     * @param int    $count The number of sort keys.
     * @param string $bind  What the cursor must belong to.
     *
     * @throws RouteProblem When it is not a cursor of this query.
     *
     * @return array ['k' => values, 'd' => 'n'|'p']
     */
    public static function cursorRead($raw, $spec, $count, $bind)
    {
        return self::_cursorDecode(self::_cursorOpen($raw, $bind), $spec, $count);
    }
    /**
     * Plans a cursor page: the ORDER BY, the keyset clause, the page size.
     *
     * The sort is the request's ?sort= or, with none, the id. It stops at the
     * first id key (the id is unique, so keys after it never matter) and ends
     * with the id, ascending, when it has none. Every key but the id must be
     * NOT NULL, from the schema manifest or, for a plugin table, from
     * information_schema (columnType() reads both): a keyset over NULLs skips
     * rows. A NOT NULL plugin column is therefore accepted. A column the
     * type lookup cannot find has no NOT NULL and is refused. A TEXT or BLOB
     * key and an enum key are refused too, unless the key says how it sorts
     * (`as`, FOGManagerController::sortExpression(); v2 only). Every key must be in the grid's
     * select list, because the cursor takes its values from the raw row.
     *
     * The keyset clause is the expanded row comparison, with each direction
     * its own: for (a DESC, id ASC) it is (a < v0) OR (a = v0 AND id > v1).
     * Each value is bound with bind() into $bindings, marked rowOnly, so the
     * filtered count never sees it. A previous page (d=p) flips every
     * direction in the ORDER BY and in the comparison; _cursorTrim() puts the
     * rows back in order.
     *
     * @param array      $classVars The class's reflected variables.
     * @param array      $columns   The grid columns.
     * @param array|null $sort      The validated ?sort= keys, or null.
     * @param string     $raw       The cursor parameter, '' for the first page.
     * @param array|null $passVars  The page request.
     * @param array      $bindings  The bindings; the keyset values are added.
     * @param string|null $bind     What a signed cursor belongs to (v2), or
     *                              null for the unsigned one of v1.
     *
     * @return array sort, keyset, passVars, len, d, spec, first, bind, as
     */
    public static function _cursorPlan(
        $classVars,
        $columns,
        $sort,
        $raw,
        $passVars,
        &$bindings,
        $bind = null
    ) {
        $start = RouteRequest::queryParam('start');
        if (null !== $start && '' !== $start) {
            throw RouteProblem::invalid(_('The cursor parameter cannot be used with start.'));
        }
        $table = $classVars['databaseTable'];
        $idColumn = (string)($classVars['databaseFields']['id'] ?? '');
        $selected = FOGManagerController::pluck($columns, 'db');
        $keys = [];
        foreach ((array)$sort as $item) {
            $keys[] = $item;
            if ($item['column'] === $idColumn) {
                break;
            }
        }
        if (count($keys) < 1 || end($keys)['column'] !== $idColumn) {
            $keys[] = [
                'key' => 'id', 'table' => $table, 'column' => $idColumn, 'dir' => 'ASC'
            ];
        }
        $spec = [];
        foreach ($keys as $item) {
            if ('' === $item['column'] || !in_array($item['column'], $selected, true)) {
                throw RouteProblem::invalid(
                    sprintf(_('Cannot page by %s with a cursor.'), $item['key'])
                );
            }
            $type = (string)self::columnType($table, $item['column']);
            if ($item['column'] !== $idColumn
                && '' === ($item['as'] ?? '')
                && false === stripos($type, 'NOT NULL')
            ) {
                throw RouteProblem::invalid(
                    sprintf(
                        _('Cannot page by %s with a cursor: the column can be NULL.'),
                        $item['key']
                    )
                );
            }
            // A TEXT or BLOB value has no bound on its length, and a cursor
            // that carries it cannot be size checked. Refuse the family.
            if ('text' !== ($item['as'] ?? '')
                && 1 === preg_match('/^(tiny|medium|long)?(text|blob)\b/i', $type)
            ) {
                throw RouteProblem::invalid(
                    sprintf(
                        _('Cannot page by %s with a cursor: the column is a text or blob type.'),
                        $item['key']
                    )
                );
            }
            // An enum sorts by its index but compares to a bound value as
            // text, so a keyset over it skips and repeats rows.
            if ('name' !== ($item['as'] ?? '') && 1 === preg_match('/^(enum|set)\b/i', $type)) {
                throw RouteProblem::invalid(
                    sprintf(
                        _('Cannot page by %s with a cursor: the column is an enum.'),
                        $item['key']
                    )
                );
            }
            $spec[] = ('DESC' === $item['dir'] ? '-' : '') . $item['key'];
        }
        $spec = implode(',', $spec);
        if ('' !== $raw && null !== $bind) {
            $raw = self::_cursorOpen($raw, $bind);
        }
        $decoded = '' === $raw ? ['k' => [], 'd' => 'n'] : self::_cursorDecode($raw, $spec, count($keys));
        $flip = 'p' === $decoded['d'];
        $order = [];
        foreach ($keys as $item) {
            $dir = $item['dir'];
            if ($flip) {
                $dir = 'ASC' === $dir ? 'DESC' : 'ASC';
            }
            $order[] = ['dir' => $dir] + $item;
        }
        $where = '';
        if ('' !== $raw) {
            $any = [];
            foreach ($order as $i => $item) {
                $all = [];
                foreach ($order as $j => $prior) {
                    if ($j > $i) {
                        break;
                    }
                    $all[] = sprintf(
                        '%s %s %s',
                        FOGManagerController::sortExpression($prior),
                        $j < $i ? '=' : ('ASC' === $prior['dir'] ? '>' : '<'),
                        self::_bindRowOnly($bindings, (string)$decoded['k'][$j])
                    );
                }
                $any[] = count($order) > 1
                    ? '(' . implode(' AND ', $all) . ')'
                    : implode(' AND ', $all);
            }
            $where = implode(' OR ', $any);
        }
        $len = (int)($passVars['length'] ?? 0);
        if ($len <= 0 || $len > FOGManagerController::MAX_ROWS) {
            $len = FOGManagerController::MAX_ROWS;
        }
        $passVars = (array)$passVars;
        $passVars['start'] = 0;
        $passVars['length'] = $len + 1;
        return [
            'sort' => $order,
            'keyset' => [
                'where' => $where,
                'columns' => array_column($keys, 'column')
            ],
            'passVars' => $passVars,
            'len' => $len,
            'd' => $decoded['d'],
            'spec' => $spec,
            'first' => '' === $raw,
            'bind' => $bind,
            // How each key sorts, for the value the cursor carries.
            'as' => array_map(
                static function (array $item) {
                    return $item['as'] ?? '';
                },
                $keys
            )
        ];
    }
    /**
     * Binds one value with bind() and marks it for the row query only.
     *
     * @param array  $bindings The bindings.
     * @param string $value    The value.
     *
     * @return string the placeholder
     */
    private static function _bindRowOnly(&$bindings, $value)
    {
        $key = FOGManagerController::bind($bindings, $value, \PDO::PARAM_STR);
        $bindings[count($bindings) - 1]['rowOnly'] = true;
        return $key;
    }
    /**
     * Cuts the extra row, puts a previous page back in order, and keeps the
     * values the next and previous cursors need.
     *
     * The query fetched len + 1 rows: the extra one only says there is more.
     *
     * @param array $data The complex() payload, with `_cursorKeys`.
     * @param array $plan The _cursorPlan() answer.
     *
     * @return array the payload with `_cursor` in place of `_cursorKeys`
     */
    public static function _cursorTrim($data, $plan)
    {
        $rows = array_values((array)($data['data'] ?? []));
        $keys = array_values((array)($data['_cursorKeys'] ?? []));
        unset($data['_cursorKeys']);
        if (count($keys) !== count($rows)) {
            $keys = [];
        }
        $more = count($rows) > $plan['len'];
        if ($more) {
            $rows = array_slice($rows, 0, $plan['len']);
            $keys = array_slice($keys, 0, $plan['len']);
        }
        if ('p' === $plan['d']) {
            $rows = array_reverse($rows);
            $keys = array_reverse($keys);
        }
        $data['data'] = $rows;
        $data['_cursor'] = [
            'more' => $more,
            'first' => $keys[0] ?? null,
            'last' => count($keys) ? $keys[count($keys) - 1] : null
        ];
        return $data;
    }
    /**
     * Writes the cursor members of the list envelope.
     *
     * nextCursor is null when no row follows; prevCursor is null on the first
     * page. nextUrl and prevUrl carry the cursor and no start, firstUrl and
     * lastUrl are null, and the Link header follows from them.
     *
     * @param ReadScope $scope The scope of the read.
     * @param mixed $data  The list payload.
     * @param array $plan The _cursorPlan() answer.
     *
     * @return mixed The payload, with the cursor members.
     */
    public static function _cursorEnvelope(ReadScope $scope, $data, $plan)
    {
        $state = (array)($data['_cursor'] ?? []);
        unset($data['_cursor']);
        $rowCount = count((array)($data['data'] ?? []));
        $first = $state['first'] ?? null;
        $last = $state['last'] ?? null;
        $more = !empty($state['more']);
        $cursor = static function (array $values, $dir) use ($plan) {
            // The value FOGManagerController::sortExpression() compares.
            foreach (array_filter($plan['as']) as $i => $as) {
                $values[$i] = 'text' === $as
                    ? mb_substr((string)$values[$i], 0, FOGManagerController::SORT_TEXT_LENGTH, 'UTF-8')
                    : (string)$values[$i];
            }
            $made = self::_cursorEncode($plan['spec'], $values, $dir);

            return null === $plan['bind'] ? $made : self::_cursorSeal($made, $plan['bind']);
        };
        if ('n' === $plan['d']) {
            $next = $more && null !== $last ? $cursor($last, 'n') : null;
            $prev = !$plan['first'] && $rowCount > 0 && null !== $first
                ? $cursor($first, 'p')
                : null;
        } else {
            $prev = $more && null !== $first ? $cursor($first, 'p') : null;
            $next = $rowCount > 0 && null !== $last ? $cursor($last, 'n') : null;
        }
        // Cursor paging has no offset, so the v1 `page.start` is null.
        $scope->v1Page = ['start' => null, 'length' => (int)$plan['len']];
        $data['recordsReturned'] = $rowCount;
        $data['nextCursor'] = $next;
        $data['prevCursor'] = $prev;
        $data['firstUrl'] = null;
        $data['lastUrl'] = null;
        $data['nextUrl'] = null === $next ? null : self::cursorUrl($next);
        $data['prevUrl'] = null === $prev ? null : self::cursorUrl($prev);
        return $data;
    }
    /**
     * The request's URL with a cursor, and no start. Every other parameter is
     * kept, as pageUrl() does.
     *
     * @param string $cursor The cursor.
     *
     * @return string
     */
    public static function cursorUrl($cursor)
    {
        return RouteListing::_requestUrlWith(['cursor' => $cursor], ['start']);
    }
    /**
     * Turn the caller-facing wildcards '*' and '+' into the SQL '%'.
     *
     * This USED to live in _buildSql(), where it ran against every filter
     * value including ones built in PHP -- so any internal lookup whose
     * value could legitimately contain '*' or '+' silently became a LIKE
     * against a wildcard. Authorization::adminExistsGiven() looked up the
     * holders of the RBAC global permission with ['name' => '*'], which
     * compiled to `rpName LIKE '%'` and matched every permission row; the
     * lockout guard consequently believed an administrator always remained
     * and let an install delete its last one.
     *
     * The convenience is real, but it belongs to values that came from the
     * request -- a URL where-string or the JSON search body -- not to
     * values assembled by code. Applying it at those two entry points
     * instead of in the builder keeps the feature and removes the trap.
     *
     * _buildSql() still switches to LIKE when a value contains '%', so a
     * caller that genuinely wants a pattern passes one and is unaffected.
     *
     * @param array $whereItems the parsed filters
     *
     * @return array
     */
    public static function expandSearchWildcards($whereItems)
    {
        foreach ((array)$whereItems as $key => $val) {
            if (is_array($val)) {
                // Array values compile to IN (...) and were never wildcarded.
                continue;
            }
            if (!is_string($val)) {
                continue;
            }
            $whereItems[$key] = str_replace(['+', '*'], '%', $val);
        }
        return $whereItems;
    }
    /**
     * Builds the sql query with the where.
     *
     * When $retWhere is false, returns ['sql' => string, 'params' => array]
     * where params contains named PDO placeholders (e.g. 'where_0' => value).
     * When $retWhere is true, returns only the WHERE clause string with values
     * safely escaped via PDO::quote() for use with the DataTables complex() path.
     *
     * @param string $sql        The sql string we need to adjust.
     * @param array  $classVars  The current class variables.
     * @param mixed  $whereItems The where items to build up.
     * @param bool   $retWhere   Only return where element.
     * @param string $operator   The logical operator between conditions.
     * @param string $orderby    How to order the returned values.
     *
     * @return string|array
     */
    /**
     * Narrows a REST list/search payload to the acting user's site scope.
     *
     * The web UI path re-lists with the in-scope ids, which keeps the row
     * counts honest. This path cannot: the payload has already been built
     * by FOGManagerController::complex() from a SQL statement assembled
     * from the request, so the boundary is applied to the rows that came
     * back. The counts are rewritten to what survived, because leaving the
     * unscoped totals in place would tell a site-restricted user how many
     * objects exist outside their scope.
     *
     * On a payload capped by MAX_ROWS (flagged `truncated`) the rows are
     * one page of the result set, so the rewritten count is a FLOOR on the
     * in-scope total rather than the total. The flag rides along and says
     * which of the two the consumer is holding. A true scoped count needs
     * the boundary pushed into the query's WHERE clause, which is a larger
     * change than this.
     *
     * @param string $classname the class being listed
     * @param mixed  $payload   The list payload.
     *
     * @return mixed The payload, with the rows out of scope dropped.
     */
    public static function _applySiteScope($classname, $payload)
    {
        $node = strtolower((string)$classname);
        if (!SiteScope::isScopedNode($node)) {
            return $payload;
        }
        $scopeIDs = Authorization::scopedObjectIDs($node);
        if (null === $scopeIDs) {
            return $payload;
        }
        if (empty($payload['data']) || !is_array($payload['data'])) {
            return $payload;
        }
        $allowed = array_flip(array_map('intval', $scopeIDs));
        $kept = [];
        foreach ($payload['data'] as $row) {
            $id = (int)(
                is_array($row) ?
                ($row['id'] ?? 0) :
                ($row->id ?? 0)
            );
            if (isset($allowed[$id])) {
                $kept[] = $row;
            }
        }
        if (count($kept) === count($payload['data'])) {
            return $payload;
        }
        // Reaching here means this filter REMOVED something, which since the
        // boundary moved into the query should not happen on the listem()
        // path -- the database was told to exclude those rows before it chose
        // the page. Removing them is still correct and this stays as the
        // fail-closed backstop; what is worth knowing is that the two
        // disagreed.
        //
        // Not every removal is a fault. search() runs this a second time
        // AFTER API_MASSDATA_MAPPING, and hooks receive `data` by reference,
        // so a plugin appending an out-of-scope row lands here by design --
        // which is also something an administrator should be able to find out
        // about.
        //
        // One line per list rather than per row, and through error() rather
        // than error_log(): a diagnostic for someone already looking, not a
        // condition to shout about on a server that is working.
        self::error(
            sprintf(
                'Route::_applySiteScope: removed %d of %d %s row(s) the query'
                . ' should already have excluded. Either the boundary did not'
                . ' reach the SQL, or something added rows after it ran.',
                count($payload['data']) - count($kept),
                count($payload['data']),
                $node
            )
        );
        $payload['data'] = array_values($kept);
        $payload['recordsFiltered'] = count($kept);
        $payload['recordsTotal'] = count($kept);
        return $payload;
    }
    /**
     * The site boundary for a read that is SERVING A REQUEST, or null.
     *
     * listem() carries the boundary unconditionally, because its row filter
     * always did. The single-purpose read routes -- names(), ids() -- cannot,
     * and the difference is not a matter of taste: getIds() and getNames()
     * are called from ~90 places in core and the services, and a daemon has
     * no FOGUser. Asking the boundary about a userless caller is answered
     * correctly and uselessly with '1=0' -- that user is in no site, so they
     * reach nothing -- and every replicator, scheduler and multicast manager
     * on a site-configured server would quietly stop finding its work.
     *
     * So the boundary applies to a request and not to a process. Same
     * predicate ids() already uses to decide whether it may answer 400 or
     * must return empty and log (sendResponse() exits, and a daemon that
     * exits is a systemd restart loop), which keeps one notion of "am I
     * serving a request" in this file rather than two.
     *
     * That predicate is load bearing. If PHP_SAPI ever stopped separating
     * these two worlds, this would fail OPEN -- a request-side caller would
     * be treated as a daemon and get no boundary. It is worth stating rather
     * than leaving to be discovered, and it is why the boundary belongs in
     * the query for a route that ALSO has an unauthenticated caller, instead
     * of a blanket filter over the payload.
     *
     * @param string $classname the entity being read
     * @param string $idExpr    the object-id column, quoted
     *
     * @return string|null the WHERE fragment, or null for no boundary
     */
    public static function _requestScopeWhere($classname, $idExpr)
    {
        $where = 'cli' === PHP_SAPI ? null : Authorization::scopedObjectWhere($classname, $idExpr);
        return 'host' === $classname
            ? self::_andWhere($where, Host::regularHostWhere($idExpr)) : $where;
    }
    /**
     * Builds the sql statement.
     *
     * @return array
     */
    public static function _buildSql(
        $sql,
        $classVars,
        $whereItems = '',
        $retWhere = false,
        $operator = 'AND',
        $orderby = 'name',
        $extraWhere = null
    ) {
        try {
            if (empty($operator)) {
                $operator = 'AND';
            }
            if (empty($orderby)) {
                $orderby = 'name';
            }

            $whereItems = self::handleWhereItems($whereItems, null, true);
            // If the caller passed any filter as an empty array, they mean
            // "value IN ()" — logically match nothing. Stripping the empty key
            // and letting the rest of the WHERE run would silently broaden
            // the query, returning rows the caller never asked for.
            $hadFilters = is_array($whereItems) && count($whereItems) > 0;
            $emptyArrayFilter = false;
            if ($hadFilters) {
                foreach ($whereItems as $v) {
                    // An operator map is compiled by listem() alone. Here it
                    // would be quoted as an IN list, so it matches nothing.
                    if (is_array($v) && (count($v) < 1 || self::_isOperatorMap($v))) {
                        $emptyArrayFilter = true;
                        break;
                    }
                }
            }
            $whereItems = array_filter(
                $whereItems ?: [],
                function ($v) {
                    return !is_array($v) || count($v) > 0;
                }
            );

            // A key the class does not declare used to compile to an empty
            // column identifier -- `WHERE `` = :where_0` -- which the DB
            // rejects outright, so the caller got a failed query instead of
            // an answer, and deletemass() callers never noticed because the
            // return is not checked. Request-supplied keys are already
            // refused by handleWhereItems(), so reaching here means PHP code
            // named a field that does not exist: a programming error.
            //
            // Match nothing rather than drop the key, for the same reason as
            // the empty IN-set above -- dropping it broadens the query. Log
            // rather than throw: the handler answers a throw with
            // sendResponse(), which exits, and in a CLI service that turns a
            // typo into a systemd restart loop (cf. 2d199fa4b).
            $unknownKeys = array_diff(
                array_keys($whereItems),
                array_keys((array)$classVars['databaseFields'])
            );
            if (count($unknownKeys) > 0) {
                self::error(
                    sprintf(
                        'Route::_buildSql: unknown filter field(s) for `%s`: %s',
                        $classVars['databaseTable'],
                        implode(', ', $unknownKeys)
                    )
                );
            }

            // Filters were supplied but nothing survived (an empty IN-set, or
            // a field the class does not declare) → match nothing.
            if ($hadFilters
                && ($emptyArrayFilter
                || count($unknownKeys) > 0
                || count($whereItems) < 1)
            ) {
                if ($retWhere) {
                    return '1=0';
                }
                $sql .= ' WHERE 1=0 ORDER BY `'
                    . (
                        isset($classVars['databaseFields'][$orderby]) ?
                        $classVars['databaseFields'][$orderby] :
                        $classVars['databaseFields']['id']
                    )
                    . '` ASC';
                return ['sql' => $sql, 'params' => []];
            }

            $params = [];
            if (count($whereItems) > 0) {
                $where = '';
                $paramIdx = 0;
                foreach ($whereItems as $key => &$field) {
                    // Another value than the column holds:
                    // RouteFieldPolicy::SHOWN_SQL.
                    $target = $classVars['shownSql'][$key]
                        ?? '`' . $classVars['databaseFields'][$key] . '`';
                    if (!$where) {
                        $where = (!$retWhere ? ' WHERE ' : ' ') . $target;
                    } else {
                        $where .= ' ' . $operator . ' ' . $target;
                    }
                    if (is_array($field)) {
                        if ($retWhere) {
                            $db = DatabaseManager::getLink();
                            $escaped = array_map([$db, 'quote'], $field);
                            $where .= ' IN (' . implode(',', $escaped) . ')';
                        } else {
                            $placeholders = [];
                            foreach ($field as $idx => $val) {
                                $pname = 'where_' . $paramIdx . '_' . $idx;
                                $placeholders[] = ':' . $pname;
                                $params[$pname] = $val;
                            }
                            $where .= ' IN (' . implode(',', $placeholders) . ')';
                        }
                    } else {
                        // No wildcard rewriting here. '*'/'+' are expanded at
                        // the request-facing entry points only (see
                        // expandSearchWildcards); a value assembled in PHP is
                        // matched literally, so a permission string like '*'
                        // or a path containing '+' cannot turn itself into a
                        // LIKE that matches far more than the caller meant. A
                        // caller wanting a pattern passes '%' explicitly.
                        $oper = false !== strpos((string)$field, '%')
                            ? 'LIKE'
                            : '=';
                        if ($retWhere) {
                            $db = DatabaseManager::getLink();
                            $where .= ' ' . $oper . ' ' . $db->quote($field);
                        } else {
                            $pname = 'where_' . $paramIdx;
                            $params[$pname] = $field;
                            $where .= ' ' . $oper . ' :' . $pname;
                        }
                    }
                    $paramIdx++;
                }
                $sql .= $where;
            }
            if ($retWhere) {
                return isset($where) ? $where : '';
            }
            // A condition the CALLER could not express as a filter -- today
            // only the site boundary, which is a subquery. ANDed after the
            // request's own filters so it can only ever narrow the result,
            // never widen it, whatever the caller passed.
            //
            // Not folded into $whereItems: those are field => value pairs
            // that get parameterised, and this is a fragment. Not applied
            // inside handleWhereItems() either, because that runs for
            // retWhere callers too and listem() already carries the boundary
            // by a different route.
            if (null !== $extraWhere && '' !== $extraWhere) {
                $sql .= (
                    count($whereItems) > 0 ?
                    ' AND ' :
                    ' WHERE '
                ) . $extraWhere;
            }
            $sql .= ' ORDER BY `'
                . (
                    isset($classVars['databaseFields'][$orderby]) ?
                    $classVars['databaseFields'][$orderby] :
                    $classVars['databaseFields']['id']
                )
                . '` ASC';

            return ['sql' => $sql, 'params' => $params];
        } catch (\Exception $e) {
            throw RouteProblem::caught($e);
        }
    }
}
