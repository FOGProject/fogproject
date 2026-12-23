<?php
/**
 * The multicast session writes of the multicast daemon (#2988).
 *
 * PHP version 7.4+
 *
 * @category MulticastSessionWrites
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Service;

use FOG\Items\MulticastSession;
use FOG\Managers\MulticastSessionManager;

/**
 * MulticastTask and MulticastManager write a session through this class. On
 * the main server each method is the write it replaces. On a storage node
 * each method asks the main server through the node report (NodeWrites,
 * ADR 0062), and the main server writes after it checks that the session is
 * the key's own: its sender node is one of the key's nodes, or it has no
 * sender and is pinned to one. A site node that cannot claim a session does
 * not start udp-sender.
 *
 * @category MulticastSessionWrites
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class MulticastSessionWrites
{
    /**
     * The friendly names of the columns mcState may change.
     *
     * @var string[]
     */
    const STATE_FIELDS = ['stateID', 'senderpid', 'sendernode', 'senderstart', 'transferstart', 'name'];

    /**
     * Claims a session for this node to send.
     *
     * @param int $sessionID The session.
     * @param int $nodeID    The node that asks.
     *
     * @return bool True when the node holds the claim now.
     */
    public static function claim(int $sessionID, int $nodeID): bool
    {
        if (!NodeWrites::route(
            ['op' => 'mcClaim', 'session' => $sessionID, 'node' => $nodeID],
            $result
        )) {
            return NodeWrites::accepted($result) && !empty($result['changed']);
        }
        return MulticastSession::claimSender($sessionID, $nodeID);
    }

    /**
     * Releases the sender reference of a session.
     *
     * @param int $sessionID The session.
     *
     * @return void
     */
    public static function release(int $sessionID): void
    {
        if (!NodeWrites::route(['op' => 'mcRelease', 'session' => $sessionID])) {
            return;
        }
        (new MulticastSessionManager())->update(
            ['id' => $sessionID],
            '',
            [
                // senderpid is a process id; sendernode is a reference and
                // its "none" is NULL. See schema step 386.
                'senderpid' => 0,
                'sendernode' => null
            ]
        );
    }

    /**
     * Changes the sender state of a session.
     *
     * @param MulticastSession $session The session.
     * @param array            $fields  friendly name (STATE_FIELDS) => value
     *
     * @return bool True when it was saved.
     */
    public static function state(MulticastSession $session, array $fields): bool
    {
        foreach ($fields as $name => $value) {
            $session->set($name, $value);
        }
        if (NodeWrites::route(
            [
                'op' => 'mcState',
                'session' => (int)$session->get('id'),
                'fields' => $fields,
            ],
            $result
        )) {
            return (bool)$session->save();
        }
        return NodeWrites::accepted($result);
    }

    /**
     * Cancels a session that has no task: only its state and its name change.
     * The main server checks that no task is associated with it. It lets a
     * storage node cancel only a session the node holds, so the node claims
     * it first and releases it last, in one request (#3462).
     *
     * @param int $sessionID The session.
     * @param int $canceled  The canceled state id.
     * @param int $nodeID    The node that asks.
     *
     * @return void
     */
    public static function cancelEmpty(int $sessionID, int $canceled, int $nodeID): void
    {
        if (!NodeWrites::routeMany(
            [
                ['op' => 'mcClaim', 'session' => $sessionID, 'node' => $nodeID],
                [
                    'op' => 'mcState',
                    'session' => $sessionID,
                    'fields' => ['stateID' => $canceled, 'name' => ''],
                ],
                ['op' => 'mcRelease', 'session' => $sessionID],
            ]
        )) {
            return;
        }
        (new MulticastSessionManager())->update(
            ['id' => $sessionID],
            '',
            ['stateID' => $canceled, 'name' => '']
        );
    }

    /**
     * Records that udp-sender began transmitting. One column, by id: never a
     * save of the first-sighting copy.
     *
     * @param int    $sessionID The session.
     * @param string $time      Y-m-d H:i:s
     *
     * @return void
     */
    public static function transferStart(int $sessionID, string $time): void
    {
        if (!NodeWrites::route(
            ['op' => 'mcState', 'session' => $sessionID, 'fields' => ['transferstart' => $time]]
        )) {
            return;
        }
        (new MulticastSessionManager())->update(
            ['id' => $sessionID],
            '',
            ['transferstart' => $time]
        );
    }

    /**
     * Writes the progress of a session.
     *
     * @param int $sessionID The session.
     * @param int $percent   The percent.
     *
     * @return void
     */
    public static function stats(int $sessionID, $percent): void
    {
        if (!NodeWrites::route(['op' => 'mcStats', 'session' => $sessionID, 'percent' => (int)$percent])) {
            return;
        }
        (new MulticastSessionManager())->update(
            ['id' => $sessionID],
            '',
            ['percent' => (int)$percent]
        );
    }

    /**
     * Cancels a session. The main server runs MulticastSession::cancel(),
     * with its task, task log and association changes.
     *
     * @param MulticastSession $session The session.
     *
     * @return bool
     */
    public static function cancel(MulticastSession $session): bool
    {
        if (!NodeWrites::route(
            ['op' => 'mcCancel', 'session' => (int)$session->get('id')],
            $result
        )) {
            return NodeWrites::accepted($result) && !empty($result['changed']);
        }
        return (bool)$session->cancel();
    }

    /**
     * Completes a session. The main server runs MulticastSession::complete().
     *
     * @param MulticastSession $session  The session.
     * @param bool             $await    Leave received tasks for their checkout.
     *
     * @return bool
     */
    public static function complete(MulticastSession $session, bool $await): bool
    {
        if (!NodeWrites::route(
            ['op' => 'mcComplete', 'session' => (int)$session->get('id'), 'await' => $await],
            $result
        )) {
            return NodeWrites::accepted($result) && !empty($result['changed']);
        }
        return (bool)$session->complete($await);
    }
}
