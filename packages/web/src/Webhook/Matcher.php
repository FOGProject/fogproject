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
 *   as "task.*", or the list is empty (every event).
 * - The owner still exists.
 * - The owner still holds webhook.view.
 * - A task event: the event's host is in the owner's site scope. A hostless
 *   event goes only to an owner who holds "*" or is not narrowed by site
 *   (SiteScope::isUnscoped()).
 * - A host, image or snapin event (EntityEvents, #3216): the owner holds
 *   "<class>.view". The owner is unrestricted or not narrowed by site, or the
 *   object is in the owner's scope. A `*.deleted` event has no object left
 *   to check. EntityEvents::audienceBefore() stores the audience with the
 *   event: the owners that had the object in scope at the delete. A
 *   site-limited owner receives the event only when it is in that audience.
 *   A missing audience fails closed.
 *
 * The checks that read the database are six callables so a test can drive
 * the filter without roles and sites: exists, can, inScope, objectInScope,
 * unrestricted and unscoped.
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
     * unscoped(int $owner), and for an entity event
     * objectInScope(string $class, int $id, int $owner); a policy without
     * it treats every object as out of scope. Null means the real
     * Authorization and SiteScope.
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
     * May this owner be told about this event. The one entry point of the
     * sender (fan-out and send time).
     *
     * A task event and webhook.test behave as ownerMayReceive() and
     * ownerMayReceiveTest() always did. A host, image or snapin event
     * (EntityEvents, #3216) needs all of these, and fails closed on each:
     * the owner exists; holds webhook.view; holds <class>.view; and is
     * unrestricted or not narrowed by site, or the object is in the owner's
     * scope. A deleted object has no scope left, so for `*.deleted` the
     * owner must be in the audience that was stored with the event.
     *
     * @param int               $ownerID  The endpoint owner.
     * @param string            $wire     The wire name.
     * @param array|null        $payload  The decoded event payload.
     * @param array|string|null $audience The wevAudience column: a JSON list
     *                                    of owner ids, or the decoded list.
     *                                    Null when the row has none.
     *
     * @return bool
     */
    public static function ownerMayReceiveEvent(
        $ownerID,
        $wire,
        $payload,
        $audience = null
    ) {
        $wire = (string)$wire;
        if (Endpoints::TEST_WIRE === $wire) {
            return self::ownerMayReceiveTest($ownerID);
        }
        if (!in_array($wire, EntityEvents::WIRE_NAMES, true)) {
            $hostID = is_array($payload)
                ? ($payload['data']['hostID'] ?? null)
                : null;
            return self::ownerMayReceive(
                $ownerID,
                null === $hostID ? null : (int)$hostID
            );
        }
        $ownerID = (int)$ownerID;
        $subject = EntityEvents::subjectOf($wire, $payload);
        if ($ownerID < 1 || null === $subject) {
            return false;
        }
        list($class, $id) = $subject;
        $p = self::_policy();
        if (!call_user_func($p['exists'], $ownerID)
            || !call_user_func($p['can'], 'webhook.view', $ownerID)
            || !call_user_func($p['can'], $class . '.view', $ownerID)
        ) {
            return false;
        }
        if (call_user_func($p['unrestricted'], $ownerID)
            || call_user_func($p['unscoped'], $ownerID)
        ) {
            return true;
        }
        if (EntityEvents::isDeleted($wire)) {
            if (is_string($audience)) {
                $audience = json_decode($audience, true);
            }
            return is_array($audience)
                && in_array($ownerID, array_map('intval', $audience), true);
        }
        return self::objectInScope($class, $id, $ownerID);
    }

    /**
     * Is this owner narrowed by site: it exists and is neither unrestricted
     * nor unscoped. EntityEvents::audienceBefore() asks it for each owner.
     *
     * @param int $ownerID The endpoint owner.
     *
     * @return bool
     */
    public static function isSiteLimited($ownerID)
    {
        $ownerID = (int)$ownerID;
        if ($ownerID < 1) {
            return false;
        }
        $p = self::_policy();
        return (bool)(
            call_user_func($p['exists'], $ownerID)
            && !call_user_func($p['unrestricted'], $ownerID)
            && !call_user_func($p['unscoped'], $ownerID)
        );
    }

    /**
     * Is this object in this owner's scope now. A policy with no
     * objectInScope callable treats every object as out of scope.
     *
     * @param string $class   host, image or snapin.
     * @param int    $id      The object id.
     * @param int    $ownerID The endpoint owner.
     *
     * @return bool
     */
    public static function objectInScope($class, $id, $ownerID)
    {
        $p = self::_policy();
        if (!isset($p['objectInScope'])) {
            return false;
        }
        return (bool)call_user_func(
            $p['objectInScope'],
            (string)$class,
            (int)$id,
            (int)$ownerID
        );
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
     * The one real answer to "is this object in this owner's scope".
     *
     * @param string $class The class key.
     * @param int    $id    The object id.
     * @param int    $owner The endpoint owner.
     *
     * @return bool
     */
    private static function _realObjectInScope($class, $id, $owner)
    {
        return Authorization::objectInScope($class, $id, $owner);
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
            // A disabled owner's endpoints stop receiving events with the
            // account (#3158 U5a), and start again when it is enabled.
            'exists' => static function ($owner) {
                $user = new User($owner);
                return $user->isValid() && !$user->isDisabled();
            },
            'can' => static function ($perm, $owner) {
                return Authorization::can($perm, $owner);
            },
            'inScope' => static function ($host, $owner) {
                return self::_realObjectInScope('host', $host, $owner);
            },
            'objectInScope' => static function ($class, $id, $owner) {
                return self::_realObjectInScope($class, $id, $owner);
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
