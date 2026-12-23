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
use FOG\Db\PDODB;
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
     * @return bool What $save returned. False too when the server refused
     *              a statement (a \PDOException from $save) or the
     *              transaction was lost. Any other Throwable from $save
     *              is rethrown, and so is a lost transaction the caller
     *              opened. Never throws for the outbox insert.
     */
    public static function transition(Task $task, $wire, callable $save)
    {
        try {
            return self::announce($task, $wire, $save);
        } catch (\PDOException $e) {
            // $save refused by the server, or a lost transaction. The
            // transaction is rolled back and no event row exists.
            self::notSaved(
                $e,
                sprintf('Task %d was not saved for %s', (int)$task->get('id'), $wire)
            );
            return false;
        }
    }

    /**
     * transition(), but a refused statement is thrown and not logged, for a
     * caller that runs the transaction again (Task::endOnce()).
     *
     * @param Task     $task As for transition().
     * @param string   $wire As for transition().
     * @param callable $save As for transition().
     *
     * @throws \Throwable whatever $save, or the server, threw
     *
     * @return bool What $save returned.
     */
    public static function announce(Task $task, $wire, callable $save)
    {
        return (bool)self::$DB->transaction(
            static function () use ($task, $wire, $save) {
                if (!$save()) {
                    // Nothing changed, so there is nothing to announce.
                    return false;
                }
                self::_insertOrFault(
                    static function () use ($task, $wire) {
                        self::_insertRows(
                            (string)$wire,
                            [self::_rowOf($task)]
                        );
                    },
                    $wire,
                    sprintf('task %d', (int)$task->get('id'))
                );
                return true;
            }
        );
    }

    /**
     * Logs a save that the server refused, or throws it again.
     *
     * A lost transaction that the caller opened took the caller's work too,
     * so that error is the caller's (#3437).
     *
     * @param \PDOException $e    The error.
     * @param string        $what What was not saved.
     *
     * @throws \PDOException when a transaction the caller opened was lost
     *
     * @return void
     */
    public static function notSaved(\PDOException $e, $what)
    {
        if (PDODB::askedToRestart($e) && self::$DB->hasActiveTransaction()) {
            throw $e;
        }
        self::logFault(sprintf('%s: %s', $what, $e->getMessage()));
    }

    /**
     * Runs a bulk update of tasks and writes one event per task it moved, in
     * ONE transaction. The set form of transition(), for a cancel or a reap
     * that moves many tasks in one statement.
     *
     * The update runs first. The tasks of $taskIDs that are in $stateID
     * afterward get a row each, one multi-row INSERT IGNORE, so a task a
     * racing writer left in another state is not announced. The row holds
     * the state the task is in then. Failure semantics are those of
     * transition(): a refused insert logs a fault and the update commits.
     *
     * @param int[]    $taskIDs The tasks the update is meant to move.
     * @param string   $wire    One of the wire name constants above.
     * @param callable $update  Does the update; returns true when it worked.
     * @param int|null $stateID Announce only tasks now in this state; null
     *                          announces every task of $taskIDs.
     *
     * @return bool What $update returned. False too when the server refused
     *              a statement (a \PDOException from $update) or the
     *              transaction was lost. Any other Throwable from $update
     *              is rethrown. Never throws for the outbox insert.
     */
    public static function transitionMany(
        array $taskIDs,
        $wire,
        callable $update,
        $stateID = null
    ) {
        $ids = array_values(
            array_unique(
                array_filter(
                    array_map('intval', $taskIDs),
                    static function ($id) {
                        return $id > 0;
                    }
                )
            )
        );
        try {
            return (bool)self::$DB->transaction(
                static function () use ($ids, $wire, $update, $stateID) {
                    if (!$update()) {
                        return false;
                    }
                    if (!$ids) {
                        return true;
                    }
                    self::_insertOrFault(
                        static function () use ($ids, $wire, $stateID) {
                            self::_insertMany($ids, (string)$wire, $stateID);
                        },
                        $wire,
                        sprintf('%d tasks', count($ids))
                    );
                    return true;
                }
            );
        } catch (\PDOException $e) {
            self::notSaved(
                $e,
                sprintf('%d tasks were not saved for %s', count($ids), $wire)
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
        return self::envelope(
            $uuid,
            $wire,
            $when,
            self::_data(self::_rowOf($task))
        );
    }

    /**
     * The four ids of a task, as an event row takes them.
     *
     * @param Task $task The task.
     *
     * @return int[] taskID, hostID, taskTypeID, stateID.
     */
    private static function _rowOf(Task $task)
    {
        return [
            (int)$task->get('id'),
            (int)$task->get('hostID'),
            (int)$task->get('typeID'),
            (int)$task->get('stateID')
        ];
    }

    /**
     * The data member of a task event: the one builder, for a Task and for a
     * row read from `tasks` by transitionMany().
     *
     * @param int[] $row taskID, hostID, taskTypeID, stateID.
     *
     * @return array
     */
    private static function _data(array $row)
    {
        list($taskID, $hostID, $typeID, $stateID) = $row;
        return [
            'taskID' => $taskID,
            // A hostless task has no host: null, not 0.
            'hostID' => $hostID < 1 ? null : $hostID,
            'taskTypeID' => $typeID,
            'stateID' => $stateID
        ];
    }

    /**
     * The members every payload carries: id, type, occurredAt and data
     * (ADR 0051 Decision 1). payload() and the test send of the webhook
     * endpoint service both build theirs here, so the two cannot differ.
     *
     * @param string    $uuid The event id.
     * @param string    $wire The wire name.
     * @param \DateTime $when The time of the event.
     * @param array     $data The ids the event carries.
     *
     * @return array
     */
    public static function envelope($uuid, $wire, \DateTime $when, array $data)
    {
        $utc = clone $when;
        $utc->setTimezone(new \DateTimeZone('UTC'));
        return [
            'id' => $uuid,
            'type' => (string)$wire,
            'occurredAt' => $utc->format('Y-m-d\TH:i:s\Z'),
            'data' => $data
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
     * Runs an event insert inside the transaction. A refused insert logs a
     * fault and the task change still commits; a lost transaction rethrows.
     *
     * @param callable $insert Does the insert.
     * @param string   $wire   The wire name.
     * @param string   $what   What the event is for, for the fault line.
     *
     * @return void
     */
    private static function _insertOrFault(callable $insert, $wire, $what)
    {
        try {
            $insert();
        } catch (\Throwable $e) {
            if (self::_transactionLost($e)) {
                // The server rolled the save back as well.
                throw $e;
            }
            // The task still commits. Say what did not happen.
            self::logFault(
                sprintf(
                    'Webhook event %s for %s was not recorded: %s',
                    $wire,
                    $what,
                    $e->getMessage()
                )
            );
        }
    }

    /**
     * Writes the event rows of the tasks of $ids that are in $stateID now,
     * read inside the transaction, after the update that moved them.
     *
     * @param int[]    $ids     The task ids.
     * @param string   $wire    The wire name.
     * @param int|null $stateID Only tasks in this state; null for all.
     *
     * @return void
     */
    private static function _insertMany(array $ids, $wire, $stateID)
    {
        foreach (array_chunk($ids, 500) as $chunk) {
            $holders = [];
            $params = [];
            foreach ($chunk as $i => $id) {
                $holders[] = ':id' . $i;
                $params[':id' . $i] = (int)$id;
            }
            $sql = 'SELECT `taskID`, `taskHostID`, `taskTypeID`, `taskStateID`'
                . ' FROM `tasks` WHERE `taskID` IN (' . implode(',', $holders)
                . ')';
            if (null !== $stateID) {
                $sql .= ' AND `taskStateID` = :state';
                $params[':state'] = (int)$stateID;
            }
            $found = self::$DB->query($sql, [], $params)
                ->fetch(\PDO::FETCH_ASSOC, 'fetch_all')
                ->get();
            $rows = [];
            foreach ((array)$found as $row) {
                $rows[] = [
                    (int)$row['taskID'],
                    (int)$row['taskHostID'],
                    (int)$row['taskTypeID'],
                    (int)$row['taskStateID']
                ];
            }
            if ($rows) {
                self::_insertRows($wire, $rows);
            }
        }
    }

    /**
     * Writes the event rows, one INSERT IGNORE. UNIQUE (taskID, wireName), so
     * a second source for the same task and wire name adds no row. An imaging
     * task with a host reaches checkout() once but two events name it.
     *
     * @param string  $wire The wire name.
     * @param array[] $rows Each: taskID, hostID, taskTypeID, stateID.
     *
     * @return void
     */
    private static function _insertRows($wire, array $rows)
    {
        $when = self::niceDate();
        $values = [];
        $params = [];
        foreach ($rows as $i => $row) {
            $uuid = self::uuid();
            // One placeholder per value: a native prepare refuses a name
            // used twice.
            $values[] = "(:uuid$i, :tid$i, :wire$i, :payload$i, :at$i, 0)";
            $params[":uuid$i"] = $uuid;
            $params[":tid$i"] = $row[0];
            $params[":wire$i"] = $wire;
            $params[":at$i"] = $when->format('Y-m-d H:i:s');
            $params[":payload$i"] = json_encode(
                self::envelope($uuid, $wire, $when, self::_data($row)),
                JSON_UNESCAPED_SLASHES
            );
        }
        self::$DB->query(
            'INSERT IGNORE INTO `webhookEvents`'
            . ' (`wevUuid`, `wevTaskID`, `wevWireName`, `wevPayload`,'
            . ' `wevOccurredAt`, `wevFannedOut`) VALUES '
            . implode(', ', $values),
            [],
            $params
        );
    }

    /**
     * Whether the server rolled back the whole transaction (a deadlock, or a
     * row that changed), which takes the task save with it.
     *
     * @param \Throwable $e What the insert threw.
     *
     * @return bool
     */
    private static function _transactionLost(\Throwable $e)
    {
        return PDODB::askedToRestart($e)
            || '40001' === (string)$e->getCode()
            || false !== stripos($e->getMessage(), 'deadlock');
    }
}
