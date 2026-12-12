<?php
/**
 * The webhook event outbox: one row per task outcome, beside the state change.
 *
 * PHP version 7.4+
 *
 * @category Outbox
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Webhook;

use FOG\Base\FOGBase;
use FOG\Items\Task;

/**
 * The webhook event outbox: one row per task outcome, beside the state change.
 *
 * ADR 0051 section 6. A task transition (complete, fail, cancel) calls
 * transition() with the save that moves the task. The save and the
 * webhookEvents insert run in ONE transaction, so a crash between them
 * cannot lose the event or announce a transition that did not happen.
 *
 * The insert has its own try/catch inside the transaction. A refused insert
 * logs a fault and the task still commits (a failed statement rolls back
 * that statement only). So a webhook problem never fails or delays a task.
 * The one exception is a deadlock, which rolls back the whole transaction on
 * the server: the save is gone with it, so that case reports false.
 *
 * This class only writes the event. It never reads the endpoint list and
 * never writes a delivery row: FOGWebhookSender fans out and sends.
 *
 * @category Outbox
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class Outbox extends FOGBase
{
    /**
     * The wire names this release sends (ADR 0051 section 6).
     *
     * @var string
     */
    const TASK_COMPLETED = 'task.completed';

    /**
     * The wire name of a failed task.
     *
     * @var string
     */
    const TASK_FAILED = 'task.failed';

    /**
     * The wire name of a canceled task.
     *
     * @var string
     */
    const TASK_CANCELED = 'task.canceled';

    /**
     * Runs a task save and writes its event in one transaction.
     *
     * @param Task     $task The task being moved. Its stateID is already set.
     * @param string   $wire One of the wire name constants above.
     * @param callable $save Does the save; returns true when it worked.
     *
     * @return bool What $save returned. False too when the transaction
     *              failed, for example on a save the server refused.
     *              Never throws for the outbox insert.
     */
    public static function transition(Task $task, $wire, callable $save)
    {
        try {
            return (bool)self::$DB->transaction(
                static function () use ($task, $wire, $save) {
                    if (!$save()) {
                        // Nothing changed, so there is nothing to announce.
                        return false;
                    }
                    try {
                        self::_insert($task, (string)$wire);
                    } catch (\Throwable $e) {
                        if (self::_transactionLost($e)) {
                            // The server rolled the save back as well.
                            throw $e;
                        }
                        // The task still commits. Say what did not happen.
                        self::logFault(
                            sprintf(
                                'Webhook event %s for task %d was not '
                                . 'recorded: %s',
                                $wire,
                                (int)$task->get('id'),
                                $e->getMessage()
                            )
                        );
                    }
                    return true;
                }
            );
        } catch (\Throwable $e) {
            // $save refused by the server, or a lost transaction. The
            // transaction is rolled back and no event row exists.
            self::logFault(
                sprintf(
                    'Task %d was not saved for %s: %s',
                    (int)$task->get('id'),
                    $wire,
                    $e->getMessage()
                )
            );
            return false;
        }
    }

    /**
     * Removes the event of a transition that was undone afterward.
     *
     * A capture whose upload cannot be moved puts the task back to its
     * earlier state after the Complete save (TaskQueue::checkout()). The
     * event written with that save would then announce a completion that did
     * not stand. Best effort: it never throws.
     *
     * @param Task   $task The task.
     * @param string $wire The wire name written by transition().
     *
     * @return void
     */
    public static function retract(Task $task, $wire)
    {
        try {
            self::$DB->query(
                'DELETE FROM `webhookEvents` WHERE `wevTaskID` = :tid'
                . ' AND `wevWireName` = :wire',
                [],
                [':tid' => (int)$task->get('id'), ':wire' => (string)$wire]
            );
        } catch (\Throwable $e) {
            self::logFault(
                sprintf(
                    'Webhook event %s for task %d was not retracted: %s',
                    $wire,
                    (int)$task->get('id'),
                    $e->getMessage()
                )
            );
        }
    }

    /**
     * The event payload, ids only (ADR 0051 Decision 1).
     *
     * @param Task      $task The task.
     * @param string    $wire The wire name.
     * @param string    $uuid The event id.
     * @param \DateTime $when The time of the event.
     *
     * @return array
     */
    public static function payload(Task $task, $wire, $uuid, \DateTime $when)
    {
        $hostID = (int)$task->get('hostID');
        $utc = clone $when;
        $utc->setTimezone(new \DateTimeZone('UTC'));
        return [
            'id' => $uuid,
            'type' => (string)$wire,
            'occurredAt' => $utc->format('Y-m-d\TH:i:s\Z'),
            'data' => [
                'taskID' => (int)$task->get('id'),
                // A hostless task has no host: null, not 0.
                'hostID' => $hostID < 1 ? null : $hostID,
                'taskTypeID' => (int)$task->get('typeID'),
                'stateID' => (int)$task->get('stateID')
            ]
        ];
    }

    /**
     * A version 4 UUID from random_bytes().
     *
     * @return string 36 characters.
     */
    public static function uuid()
    {
        $bytes = random_bytes(16);
        // Version 4 in the high nibble of byte 6, variant 10xx in byte 8.
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);
        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12)
        );
    }

    /**
     * Writes the event row. INSERT IGNORE on UNIQUE (taskID, wireName), so a
     * second source for the same task and wire name adds no row. An imaging
     * task with a host reaches checkout() once but two events name it.
     *
     * @param Task   $task The task.
     * @param string $wire The wire name.
     *
     * @return void
     */
    private static function _insert(Task $task, $wire)
    {
        $when = self::niceDate();
        $uuid = self::uuid();
        self::$DB->query(
            'INSERT IGNORE INTO `webhookEvents`'
            . ' (`wevUuid`, `wevTaskID`, `wevWireName`, `wevPayload`,'
            . ' `wevOccurredAt`, `wevFannedOut`)'
            . ' VALUES (:uuid, :tid, :wire, :payload, :at, 0)',
            [],
            [
                ':uuid' => $uuid,
                ':tid' => (int)$task->get('id'),
                ':wire' => $wire,
                ':payload' => json_encode(
                    self::payload($task, $wire, $uuid, $when),
                    JSON_UNESCAPED_SLASHES
                ),
                ':at' => $when->format('Y-m-d H:i:s')
            ]
        );
    }

    /**
     * Whether the server rolled back the whole transaction (a deadlock),
     * which takes the task save with it.
     *
     * @param \Throwable $e What the insert threw.
     *
     * @return bool
     */
    private static function _transactionLost(\Throwable $e)
    {
        return '40001' === (string)$e->getCode()
            || false !== stripos($e->getMessage(), 'deadlock');
    }
}
