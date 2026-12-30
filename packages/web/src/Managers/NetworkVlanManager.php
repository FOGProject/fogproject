<?php
/**
 * Network VLAN manager.
 *
 * PHP version 7.4+
 *
 * @category NetworkVlanManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Base\FOGManagerController;

/**
 * Network VLAN manager.
 *
 * Two jobs. The VLANs page stores and reads rows with add(), requestRemove(),
 * requestConfirm(), find() and listing(). FOGNetworkServices (root, on the
 * master node) takes a row with next() and claim(), records what the platform
 * did with setAwaiting() and finish(), and closes the rows a killed run left
 * with failInterrupted().
 *
 * A ROW'S LIFE. An add is pending, applying, awaiting, then confirmed (or
 * rolledback, or failed). A remove keeps the row confirmed with the action
 * "remove" until the daemon takes it: removing, awaiting, then removed. A
 * removal that is not confirmed is rolled back, and the row is confirmed
 * again. So a row is confirmed only while the interface is there and FOG made
 * it, which is what a removal is allowed on.
 *
 * NO UPSERT. The table has a unique key on (nvParent, nvVID). add() is a plain
 * INSERT, never ON DUPLICATE KEY UPDATE or REPLACE, so a duplicate is an
 * exception and can never overwrite a live row. A row that has finished
 * (removed, rolledback or failed) holds no interface, and add() deletes it
 * first, in the same transaction.
 *
 * @category NetworkVlanManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NetworkVlanManager extends FOGManagerController
{
    /**
     * The table name.
     *
     * @var string
     */
    public $tablename = 'networkVlans';
    /**
     * The column nvMessage is varchar(255).
     *
     * @var int
     */
    const MAX_MESSAGE = 255;
    /**
     * The rows a daemon pass may take: an add that waits, and a confirmed
     * row that a removal was requested for.
     *
     * @var string
     */
    const TAKE = "((`nvState` = 'pending' AND `nvAction` = 'add')"
        . " OR (`nvState` = 'confirmed' AND `nvAction` = 'remove'))";
    /**
     * The columns of a read.
     *
     * @var string
     */
    const COLUMNS = '`nvID`,`nvParent`,`nvVID`,`nvAddress`,`nvState`,'
        . '`nvAction`,`nvConfirm`,`nvDeadline`,`nvMessage`,`nvCreatedBy`,'
        . '`nvCreatedAt`,`nvUpdatedAt`';
    /**
     * Turns a table row into the shape the page and the daemon read.
     *
     * @param array $r the row
     *
     * @return array id, parent, vid, address, state, action, confirm (bool),
     *               deadline (null for none), message, createdBy (null for
     *               none), createdAt, updatedAt (null for none)
     */
    private function _shape(array $r)
    {
        return [
            'id' => (int)$r['nvID'],
            'parent' => (string)$r['nvParent'],
            'vid' => (int)$r['nvVID'],
            'address' => (string)$r['nvAddress'],
            'state' => (string)$r['nvState'],
            'action' => (string)$r['nvAction'],
            'confirm' => 1 === (int)$r['nvConfirm'],
            'deadline' => null === $r['nvDeadline']
                ? null
                : (string)$r['nvDeadline'],
            'message' => (string)$r['nvMessage'],
            'createdBy' => null === $r['nvCreatedBy']
                ? null
                : (int)$r['nvCreatedBy'],
            'createdAt' => (string)$r['nvCreatedAt'],
            'updatedAt' => null === $r['nvUpdatedAt']
                ? null
                : (string)$r['nvUpdatedAt'],
        ];
    }
    /**
     * Stores a new VLAN, pending.
     *
     * A plain INSERT. The pair (parent, vid) that a live row holds makes the
     * unique key refuse it, and the PDOException reaches the caller. A
     * finished row of the same pair is deleted first, in one transaction: a
     * failed insert leaves it where it was.
     *
     * @param array  $values the VALIDATED values, NetworkVlans::validate():
     *                       parent, vid, address
     * @param int    $userId the acting user's id, 0 when there is none
     * @param string $now    the storage-zone datetime; only a test passes it
     *
     * @return int the id of the new row
     */
    public function add(array $values, $userId, $now = null)
    {
        $now = null === $now ? self::storageNow() : (string)$now;
        $db = self::$DB->link();
        $db->beginTransaction();
        try {
            $db->prepare(
                'DELETE FROM `networkVlans` WHERE `nvParent` = ? AND `nvVID` = ?'
                . " AND `nvState` IN ('rolledback','failed','removed')"
            )->execute([(string)$values['parent'], (int)$values['vid']]);
            $db->prepare(
                'INSERT INTO `networkVlans` (`nvParent`,`nvVID`,`nvAddress`,'
                . '`nvCreatedBy`,`nvCreatedAt`) VALUES (?,?,?,?,?)'
            )->execute(
                [
                    (string)$values['parent'],
                    (int)$values['vid'],
                    (string)$values['address'],
                    (int)$userId > 0 ? (int)$userId : null,
                    $now,
                ]
            );
            $id = (int)$db->lastInsertId();
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
        return $id;
    }
    /**
     * Asks for a confirmed VLAN to be removed.
     *
     * The row stays confirmed, which is what a removal is allowed on; the
     * action says what the daemon does with it. A row in any other state, or
     * with a removal already asked for, changes nothing.
     *
     * @param int    $id  the row id
     * @param string $now the storage-zone datetime; only a test passes it
     *
     * @return bool true when this call asked for it
     */
    public function requestRemove($id, $now = null)
    {
        $now = null === $now ? self::storageNow() : (string)$now;
        $st = self::$DB->link()->prepare(
            "UPDATE `networkVlans` SET `nvAction` = 'remove',`nvConfirm` = 0,"
            . '`nvMessage` = ?,`nvUpdatedAt` = ?'
            . " WHERE `nvID` = ? AND `nvState` = 'confirmed' AND `nvAction` = 'add'"
        );
        $st->execute(['', $now, (int)$id]);
        return 1 === $st->rowCount();
    }
    /**
     * Confirms a change that is awaiting, before its deadline.
     *
     * Called by a request that arrived after the change was applied, which is
     * the proof that the administrator can still reach the server. The daemon
     * reads the flag and tells the platform to keep the change.
     *
     * @param int    $id  the row id
     * @param string $now the storage-zone datetime; only a test passes it
     *
     * @return bool true when the row was awaiting and its deadline is ahead
     */
    public function requestConfirm($id, $now = null)
    {
        $now = null === $now ? self::storageNow() : (string)$now;
        $st = self::$DB->link()->prepare(
            "UPDATE `networkVlans` SET `nvConfirm` = 1 WHERE `nvID` = ?"
            . " AND `nvState` = 'awaiting' AND `nvDeadline` > ?"
        );
        $st->execute([(int)$id, $now]);
        return 1 === $st->rowCount();
    }
    /**
     * One row.
     *
     * @param int $id the row id
     *
     * @return array|null the _shape() of it, null when there is none
     */
    public function find($id)
    {
        $st = self::$DB->link()->prepare(
            'SELECT ' . self::COLUMNS . ' FROM `networkVlans` WHERE `nvID` = ?'
        );
        $st->execute([(int)$id]);
        $r = $st->fetch(\PDO::FETCH_ASSOC);
        $st->closeCursor();
        return false === $r ? null : $this->_shape($r);
    }
    /**
     * Every row, for the checks of a new change and for the page.
     *
     * Not scoped: a duplicate is a duplicate whatever the user can see.
     *
     * @return array each the _shape() of a row, oldest first
     */
    public function listing()
    {
        return $this->_select('', 0);
    }
    /**
     * The row the daemon takes next, if there is one.
     *
     * @return array|null the _shape() of the oldest row that waits
     */
    public function next()
    {
        $rows = $this->_select('WHERE ' . self::TAKE, 1);
        return [] === $rows ? null : $rows[0];
    }
    /**
     * The rows a change is under way on: applying, removing or awaiting.
     *
     * @return array each the _shape() of a row
     */
    public function active()
    {
        return $this->_select(
            "WHERE `nvState` IN ('applying','removing','awaiting')",
            0
        );
    }
    /**
     * The confirmed rows: the interfaces FOG made and that are there.
     *
     * @return array each the _shape() of a row
     */
    public function confirmed()
    {
        return $this->_select("WHERE `nvState` = 'confirmed'", 0);
    }
    /**
     * Reads rows, oldest first.
     *
     * @param string $where a fixed WHERE clause, '' for none
     * @param int    $limit the most rows, 0 for no limit
     *
     * @return array each the _shape() of a row
     */
    private function _select($where, $limit)
    {
        $rows = (array)self::$DB
            ->query(
                'SELECT ' . self::COLUMNS . ' FROM `networkVlans` '
                . $where . ' ORDER BY `nvID`'
                . ($limit > 0 ? ' LIMIT ' . (int)$limit : '')
            )
            ->fetch('', 'fetch_all')
            ->get();
        return array_map([$this, '_shape'], $rows);
    }
    /**
     * Takes a row for the daemon: pending -> applying, or a confirmed row
     * with a removal asked for -> removing.
     *
     * One conditional UPDATE, so a row that changed since next() read it
     * changes nothing and the caller skips it.
     *
     * @param int    $id  the row id
     * @param string $now the storage-zone datetime; only a test passes it
     *
     * @return bool true when this call took it
     */
    public function claim($id, $now = null)
    {
        $now = null === $now ? self::storageNow() : (string)$now;
        $st = self::$DB->link()->prepare(
            "UPDATE `networkVlans` SET `nvState` = IF(`nvAction` = 'remove',"
            . "'removing','applying'),`nvConfirm` = 0,`nvMessage` = ?,"
            . '`nvUpdatedAt` = ? WHERE `nvID` = ? AND ' . self::TAKE
        );
        $st->execute(['', $now, (int)$id]);
        return 1 === $st->rowCount();
    }
    /**
     * Records that the change is live and the platform will undo it at the
     * deadline: applying or removing -> awaiting.
     *
     * @param int    $id       the row id
     * @param string $deadline the storage-zone datetime of the deadline
     * @param string $message  what the daemon says
     * @param string $now      the storage-zone datetime; only a test passes it
     *
     * @return bool true when a row was updated
     */
    public function setAwaiting($id, $deadline, $message, $now = null)
    {
        $now = null === $now ? self::storageNow() : (string)$now;
        $st = self::$DB->link()->prepare(
            "UPDATE `networkVlans` SET `nvState` = 'awaiting',`nvDeadline` = ?,"
            . '`nvConfirm` = 0,`nvMessage` = ?,`nvUpdatedAt` = ?'
            . " WHERE `nvID` = ? AND `nvState` IN ('applying','removing')"
        );
        $st->execute(
            [
                $deadline,
                mb_substr((string)$message, 0, self::MAX_MESSAGE),
                $now,
                (int)$id,
            ]
        );
        return 1 === $st->rowCount();
    }
    /**
     * Ends a change the daemon took: the new state and action, no deadline,
     * no confirmation.
     *
     * @param int    $id      the row id
     * @param string $state   confirmed, rolledback, failed or removed
     * @param string $action  add or remove; a row that stays or comes back is
     *                        add, a row that was removed is remove
     * @param string $message what happened, for the page
     * @param string $now     the storage-zone datetime; only a test passes it
     *
     * @return bool true when a row was updated
     */
    public function finish($id, $state, $action, $message, $now = null)
    {
        if (!in_array($state, ['confirmed', 'rolledback', 'failed', 'removed'], true)
            || !in_array($action, ['add', 'remove'], true)
        ) {
            throw new \InvalidArgumentException('state');
        }
        $now = null === $now ? self::storageNow() : (string)$now;
        $st = self::$DB->link()->prepare(
            'UPDATE `networkVlans` SET `nvState` = ?,`nvAction` = ?,'
            . '`nvDeadline` = NULL,`nvConfirm` = 0,`nvMessage` = ?,'
            . '`nvUpdatedAt` = ? WHERE `nvID` = ?'
            . " AND `nvState` IN ('applying','removing','awaiting')"
        );
        $st->execute(
            [
                $state,
                $action,
                mb_substr((string)$message, 0, self::MAX_MESSAGE),
                $now,
                (int)$id,
            ]
        );
        return 1 === $st->rowCount();
    }
    /**
     * Fails a confirmed VLAN that the daemon checked again and left out of
     * the file, because the server no longer allows it to stay.
     *
     * @param int    $id      the row id
     * @param string $message why, for the page
     * @param string $now     the storage-zone datetime; only a test passes it
     *
     * @return bool true when a confirmed row was updated
     */
    public function failKept($id, $message, $now = null)
    {
        $now = null === $now ? self::storageNow() : (string)$now;
        $st = self::$DB->link()->prepare(
            "UPDATE `networkVlans` SET `nvState` = 'failed',`nvAction` = 'add',"
            . '`nvDeadline` = NULL,`nvConfirm` = 0,`nvMessage` = ?,'
            . '`nvUpdatedAt` = ? WHERE `nvID` = ?'
            . " AND `nvState` = 'confirmed'"
        );
        $st->execute([mb_substr((string)$message, 0, self::MAX_MESSAGE), $now, (int)$id]);
        return 1 === $st->rowCount();
    }
    /**
     * Closes the rows a killed run left applying or removing.
     *
     * Done once, on the first pass of a daemon. The platform undoes an
     * unconfirmed change by itself, so a row that never reached "awaiting"
     * has no deadline the daemon can read. An add is failed. A removal is
     * confirmed again: the interface may well be there, and FOG still owns
     * it.
     *
     * @param string $now the storage-zone datetime; only a test passes it
     *
     * @return int how many rows were closed
     */
    public function failInterrupted($now = null)
    {
        $now = null === $now ? self::storageNow() : (string)$now;
        $db = self::$DB->link();
        $one = $db->prepare(
            "UPDATE `networkVlans` SET `nvState` = 'failed',`nvMessage` = ?,"
            . "`nvUpdatedAt` = ? WHERE `nvState` = 'applying'"
        );
        $one->execute(
            [
                'The service stopped while this change was being applied. The server undoes a change that is not confirmed. Check the interface, then add it again.',
                $now,
            ]
        );
        $two = $db->prepare(
            "UPDATE `networkVlans` SET `nvState` = 'confirmed',"
            . "`nvAction` = 'add',`nvMessage` = ?,`nvUpdatedAt` = ?"
            . " WHERE `nvState` = 'removing'"
        );
        $two->execute(
            [
                'The service stopped while this removal was being applied. Check the interface.',
                $now,
            ]
        );
        return $one->rowCount() + $two->rowCount();
    }
    /**
     * Which field a duplicate-key exception is about.
     *
     * @param \Throwable $e what add() threw
     *
     * @return string 'vid' for a duplicate of the (parent, vid) key; '' for
     *                any other error
     */
    public static function duplicateField(\Throwable $e)
    {
        if (!$e instanceof \PDOException
            || 1062 !== (int)($e->errorInfo[1] ?? 0)
        ) {
            return '';
        }
        return false !== strpos((string)($e->errorInfo[2] ?? ''), 'nvParentVID')
            ? 'vid'
            : '';
    }
}
