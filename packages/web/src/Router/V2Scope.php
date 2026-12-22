<?php
/**
 * The site boundary of the v2 classes that name no host in a column.
 *
 * PHP version 7.4+
 *
 * @category V2Scope
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

use FOG\Auth\Authorization;
use FOG\Base\FOGBase;

/**
 * Which rows of `site`, `multicastsession` and `history` a caller may see.
 *
 * RouteQuery::_ownerScopeWhere() reads the owner of a row from its columns.
 * These three have no such column, so v1 lists every row. v2 does not
 * (ADR 0050). One SQL fragment decides for a list, its total, a single read
 * and a write, so they cannot disagree.
 *
 * @category V2Scope
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class V2Scope extends FOGBase
{
    /**
     * The history subjects that have a site of their own. A row about
     * anything else, or about nothing, cannot be shown to be in a site.
     */
    const SUBJECTS = ['host', 'group', 'user', 'usergroup', 'task'];
    /**
     * The rows of a class the caller may see, as SQL.
     *
     * @param string $class The lowercased class.
     *
     * @return string|null The WHERE fragment, or null for no boundary.
     */
    public static function where($class)
    {
        switch ($class) {
            case 'site':
                return Authorization::scopedSiteWhere('`sites`.`siteID`');
            case 'multicastsession':
                // One host in the caller's sites is enough to see it. A
                // write still needs every host (RouteTasking::_rowHosts()).
                $hosts = Authorization::scopedObjectWhere('host', '`st`.`taskHostID`');
                if (null === $hosts) {
                    return null;
                }

                return '(`multicastSessions`.`msID` IN ('
                    . 'SELECT `st`.`taskMulticastSessionID` FROM `tasks` `st`'
                    . " WHERE `st`.`taskMulticastSessionID` IS NOT NULL AND $hosts)"
                    . ' OR `multicastSessions`.`msID` IN ('
                    . 'SELECT `sa`.`msID` FROM `multicastSessionsAssoc` `sa`'
                    . " INNER JOIN `tasks` `st` ON `st`.`taskID` = `sa`.`tID` WHERE $hosts))";
            case 'history':
                return self::_history();
        }

        return null;
    }
    /**
     * Refuses a row the caller may not see, with the 404 of a missing one.
     *
     * @param string $class The lowercased class.
     * @param int    $id    The id.
     *
     * @throws RouteProblem 404.
     *
     * @return void
     */
    public static function assertVisible($class, $id)
    {
        if (!self::visible($class, $id)) {
            throw new RouteProblem(HTTPResponseCodes::HTTP_NOT_FOUND, Problem::notFound($class));
        }
    }
    /**
     * Whether the caller may see one row.
     *
     * @param string $class The lowercased class.
     * @param int    $id    The id.
     *
     * @return bool
     */
    public static function visible($class, $id)
    {
        $where = self::where($class);
        if (null === $where) {
            return true;
        }
        $classVars = RouteRead::_classVars($class);
        $res = self::$DB->query(
            sprintf(
                'SELECT COUNT(*) AS `cnt` FROM `%1$s` WHERE `%1$s`.`%2$s` = :id AND %3$s',
                $classVars['databaseTable'],
                $classVars['databaseFields']['id'],
                $where
            ),
            [],
            ['id' => (int)$id]
        );
        // A read that fails proves nothing, so it shows nothing.
        return false === $res->error
            && (int)($res->fetch()->get()['cnt'] ?? 0) > 0;
    }
    /**
     * The history rows whose subject the caller may see.
     *
     * @return string|null
     */
    private static function _history()
    {
        $id = '`history`.`hSubjectID`';
        $rules = ['site' => Authorization::scopedSiteWhere($id)];
        foreach (self::SUBJECTS as $node) {
            $rules[$node] = Authorization::scopedObjectWhere($node, $id);
        }
        if (!count(array_filter($rules))) {
            return null;
        }
        $any = [];
        foreach ($rules as $node => $rule) {
            $any[] = "(`history`.`hSubjectType` = '$node'" . (null === $rule ? ')' : " AND $rule)");
        }

        return '(' . implode(' OR ', $any) . ')';
    }
}
