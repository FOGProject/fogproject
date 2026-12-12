<?php
/**
 * Which endpoints receive which event.
 *
 * PHP version 7.4+
 *
 * @category Matcher
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Webhook;

use FOG\Auth\Authorization;
use FOG\Auth\SiteScope;
use FOG\Items\User;

/**
 * Which endpoints receive which event.
 *
 * ADR 0051 section 6 ("Access"). The sender runs with no signed-in user, so
 * every check here names the endpoint OWNER explicitly. An event goes to an
 * endpoint only when all of these hold. It fails closed on each one:
 *
 * - The endpoint's event list names the wire name, or a prefix entry such
 *   as "task.*", or the list is empty (all three events).
 * - The owner still exists.
 * - The owner still holds webhook.view.
 * - The event's host is in the owner's site scope. A hostless event goes
 *   only to an owner who holds "*" or is not narrowed by site
 *   (SiteScope::isUnscoped()).
 *
 * The checks that read the database are four callables so a test can drive
 * the filter without roles and sites.
 *
 * @category Matcher
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Matcher
{
    /**
     * A test replaces the policy with an array of callables:
     * exists(int $owner), can(string $perm, int $owner),
     * inScope(int $host, int $owner), unrestricted(int $owner),
     * unscoped(int $owner). Null means the real Authorization and SiteScope.
     *
     * @var array|null
     */
    public static $policy = null;

    /**
     * Does an endpoint's event list cover a wire name.
     *
     * @param array  $events The decoded wepEvents list.
     * @param string $wire   The wire name, for example task.failed.
     *
     * @return bool
     */
    public static function eventMatches(array $events, $wire)
    {
        // Empty means all events this release sends.
        if ([] === $events) {
            return true;
        }
        foreach ($events as $entry) {
            $entry = (string)$entry;
            if ($entry === $wire) {
                return true;
            }
            // A prefix entry: "task.*" covers "task.failed". "*" alone is
            // not a documented entry, so it is not a prefix.
            if ('.*' === substr($entry, -2) && strlen($entry) > 2) {
                $prefix = substr($entry, 0, -1);
                if (0 === strncmp($wire, $prefix, strlen($prefix))) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * May this owner be told about an event on this host.
     *
     * @param int      $ownerID The endpoint owner.
     * @param int|null $hostID  The event's host, or null for a hostless one.
     *
     * @return bool
     */
    public static function ownerMayReceive($ownerID, $hostID)
    {
        $ownerID = (int)$ownerID;
        if ($ownerID < 1) {
            return false;
        }
        $p = self::_policy();
        if (!call_user_func($p['exists'], $ownerID)) {
            return false;
        }
        if (!call_user_func($p['can'], 'webhook.view', $ownerID)) {
            return false;
        }
        if (null === $hostID || (int)$hostID < 1) {
            return (bool)(
                call_user_func($p['unrestricted'], $ownerID)
                || call_user_func($p['unscoped'], $ownerID)
            );
        }
        return (bool)call_user_func($p['inScope'], (int)$hostID, $ownerID);
    }

    /**
     * May this owner receive a webhook.test delivery. That event has no host,
     * so only the owner's existence and webhook.view matter. The sender
     * checks it at send time, as ownerMayReceive() does for a real event.
     *
     * @param int $ownerID The endpoint owner.
     *
     * @return bool
     */
    public static function ownerMayReceiveTest($ownerID)
    {
        $ownerID = (int)$ownerID;
        if ($ownerID < 1) {
            return false;
        }
        $p = self::_policy();
        return (bool)(
            call_user_func($p['exists'], $ownerID)
            && call_user_func($p['can'], 'webhook.view', $ownerID)
        );
    }

    /**
     * The policy callables.
     *
     * @return array
     */
    private static function _policy()
    {
        if (null !== self::$policy) {
            return self::$policy;
        }
        return [
            'exists' => static function ($owner) {
                return (new User($owner))->isValid();
            },
            'can' => static function ($perm, $owner) {
                return Authorization::can($perm, $owner);
            },
            'inScope' => static function ($host, $owner) {
                return Authorization::objectInScope('host', $host, $owner);
            },
            'unrestricted' => static function ($owner) {
                return Authorization::isUnrestricted($owner);
            },
            'unscoped' => static function ($owner) {
                return SiteScope::isUnscoped($owner);
            }
        ];
    }
}
