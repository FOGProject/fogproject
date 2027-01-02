<?php
/**
 * The boundary of the v2 rows that v1 does not bound.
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
use FOG\Items\AgentEnrollment;
use FOG\Items\Host;
use FOG\Items\MulticastSession;
use FOG\Managers\BootPinManager;
use FOG\Webhook\Endpoints;

/**
 * Which rows a caller may see, where RouteQuery::_ownerScopeWhere() does not
 * say it.
 *
 * v1 lists every `site`. A `multicastsession` follows the v1 rule. A `history`
 * row must also name a subject that has a site.
 * A webhook belongs to a user and an image row to an image, which v1 checks in
 * the fixed routes of each. An agent enrollment follows the v1 rule. One SQL
 * fragment decides for a list, its total, a single read and a write, so they
 * cannot disagree (ADR 0050).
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
     * @param string $enrollmentState The enrollment view selected by the caller.
     *
     * @return string|null The WHERE fragment, or null for no boundary.
     */
    public static function where($class, string $enrollmentState = AgentEnrollment::STATE_PENDING)
    {
        switch ($class) {
            case 'site':
                return Authorization::scopedSiteWhere('`sites`.`siteID`');
            case 'multicastsession':
                // v1 has the rule (#3414). A write still needs every host
                // (RouteTasking::_rowHosts()).
                return MulticastSession::scopeWhere();
            case 'history':
                return self::_history();
            case 'webhookendpoint':
                // A webhook is its owner's (Endpoints::seesAll()), and what it
                // sent goes with it.
                return self::_ownWebhooks('`webhookEndpoints`.`wepID`');
            case 'webhookdelivery':
                return self::_ownWebhooks('`webhookDeliveries`.`wdlEndpointID`');
            case 'webhookattempt':
                $own = self::_ownDeliveries();

                return null === $own
                    ? null
                    : '`webhookAttempts`.`watDeliveryID` IN ('
                        . "SELECT `d`.`wdlID` FROM `webhookDeliveries` `d` WHERE $own)";
            case 'webhookevent':
                $own = self::_ownDeliveries();

                return null === $own
                    ? null
                    : '`webhookEvents`.`wevID` IN ('
                        . "SELECT `d`.`wdlEventID` FROM `webhookDeliveries` `d` WHERE $own)";
            case 'imagearchive':
                // As visible as the image, like the next two.
                return Authorization::scopedObjectWhere('image', '`imageArchive`.`iaImageID`');
            case 'imagerestore':
                return Authorization::scopedObjectWhere('image', '`imageRestore`.`irSourceImageID`');
            case 'imageverification':
                return Authorization::scopedObjectWhere('image', '`imageVerifications`.`ivImageID`');
            case 'agentenrollment':
                $state = AgentEnrollment::STATE_DENIED === $enrollmentState
                    ? AgentEnrollment::STATE_DENIED
                    : AgentEnrollment::STATE_PENDING;
                return RouteQuery::_andWhere(
                    "`agentEnrollment`.`aeState` = '" . $state . "'",
                    self::_enrollmentHost()
                );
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
     * The ids of a class the caller may see, of the ones given.
     *
     * It asks for the boundary as SQL, which every plugin that bounds a list
     * answers. The id form is optional for a plugin
     * (docs/plugin-development.md, 8a), so a check on that form alone would
     * miss its boundary.
     *
     * @param string $class The lowercased class.
     * @param array  $ids   The ids.
     *
     * @return array
     */
    public static function visibleIds($class, array $ids)
    {
        $ids = array_values(array_unique(array_map('intval', $ids)));
        $vars = RouteRead::_classVars($class);
        $table = $vars['databaseTable'];
        $column = sprintf('`%s`.`%s`', $table, $vars['databaseFields']['id']);
        $where = Authorization::scopedObjectWhere($class, $column);
        if (null === $where || !count($ids)) {
            return $ids;
        }
        $rows = (array)self::$DB->query(
            sprintf('SELECT %1$s AS `oid` FROM `%2$s` WHERE %1$s IN (%3$s) AND %4$s', $column, $table, implode(',', $ids), $where)
        )->fetch(\PDO::FETCH_ASSOC, 'fetch_all')->get();

        return array_map('intval', array_column($rows, 'oid'));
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
        // The target of a PIN is an image or a session, by its row.
        if ('bootpin' === $class) {
            return (new BootPinManager())->canSee($id);
        }
        $where = self::where($class);

        return null === $where || RouteQuery::_rowsMatch($class, [(int)$id], $where);
    }
    /**
     * Whether a row is there for the caller, by the boundary RouteRead::listem()
     * gives the v2 list of the class. An agent enrollment that is decided is
     * there too: its actions answer 409.
     *
     * One query answers for a row that does not exist and for one the caller
     * may not see, so they get one answer also when a boundary cannot be read.
     * A boot PIN has no boundary in SQL: visible() decides after this. A failed
     * read answers no, except in a transaction, where it throws.
     *
     * @param string $class The lowercased class.
     * @param int    $id    The id.
     *
     * @return bool
     */
    public static function has($class, $id)
    {
        $where = 'agentenrollment' === $class ? self::_enrollmentHost() : self::where($class);
        if (!isset(V2Routes::SERVICES[$class])) {
            $classVars = RouteRead::_classVars($class);
            $where = RouteQuery::_andWhere(
                $where,
                RouteQuery::_ownerScopeWhere($class, $classVars, $classVars['databaseTable'])
            );
        }
        if ('host' === $class) {
            // A temporary maintenance host is in no v2 list and no v2 read.
            $where = RouteQuery::_andWhere($where, Host::regularHostWhere('`hosts`.`hostID`'));
        }

        return RouteQuery::_rowsMatch($class, [(int)$id], $where);
    }
    /**
     * The agent enrollments the caller may see, by the rule of the v1 list
     * and of the actions (RouteQuery::_enrollmentScopeWhere(), #4519).
     *
     * @return string|null
     */
    private static function _enrollmentHost()
    {
        return RouteQuery::_ownerScopeWhere(
            'agentenrollment',
            RouteRead::_classVars('agentenrollment'),
            'agentEnrollment'
        );
    }
    /**
     * The deliveries `d` of the webhooks of the caller, without the ones that
     * a plugin hides, or null for a caller who sees all.
     *
     * @return string|null
     */
    private static function _ownDeliveries()
    {
        $own = self::_ownWebhooks('`d`.`wdlEndpointID`');

        return null === $own
            ? null
            : RouteQuery::_andWhere($own, Authorization::scopedObjectWhere('webhookdelivery', '`d`.`wdlID`'));
    }
    /**
     * The webhooks the caller owns, without the ones that a plugin hides, or
     * null for a caller who sees all.
     *
     * @param string $id The column that holds the webhook's id.
     *
     * @return string|null
     */
    private static function _ownWebhooks($id)
    {
        if (Endpoints::seesAll()) {
            return null;
        }
        $caller = Endpoints::callerID();
        if ($caller < 1) {
            return '1=0';
        }
        $where = RouteQuery::_andWhere(
            "`o`.`wepOwnerID` = $caller",
            Authorization::scopedObjectWhere('webhookendpoint', '`o`.`wepID`')
        );

        return "$id IN (SELECT `o`.`wepID` FROM `webhookEndpoints` `o` WHERE $where)";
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
