<?php
/**
 * Network reservation manager.
 *
 * PHP version 7.4+
 *
 * @category NetworkReservationManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Auth\Authorization;
use FOG\Base\FOGManagerController;
use FOG\Router\Route;

/**
 * Network reservation manager.
 *
 * Two jobs. The Reservations page stores and reads reservations with add(),
 * edit(), setEnabled(), remove() and listing(). FOGNetworkServices (root, on
 * the master node) reads the enabled rows with enabled() and records what
 * happened with setStates().
 *
 * NO UPSERT. The table has a unique key on (family, client) and one on
 * (family, address). add() and edit() are plain INSERT and UPDATE, never
 * ON DUPLICATE KEY UPDATE or REPLACE, so a duplicate is an exception the page
 * shows (duplicateField()) and it can never overwrite another row.
 *
 * @category NetworkReservationManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NetworkReservationManager extends FOGManagerController
{
    /**
     * The table name.
     *
     * @var string
     */
    public $tablename = 'networkReservations';
    /**
     * The most reservations the daemon writes. The installer reads 4096.
     *
     * @var int
     */
    const MAX_ROWS = 4096;
    /**
     * The column nrMessage is varchar(1024).
     *
     * @var int
     */
    const MAX_MESSAGE = 1024;
    /**
     * The new nrUpdatedAt of an edit, with two placeholders, both the time of
     * the edit. It is always later than the old value, even for a second edit
     * in the same second, so setStates() can tell that the row changed since
     * the daemon read it.
     *
     * @var string
     */
    const NEXT_UPDATE = 'IF(`nrUpdatedAt` >= ?, `nrUpdatedAt` + INTERVAL 1 SECOND, ?)';
    /**
     * The columns of a read.
     *
     * @var string
     */
    const COLUMNS = '`nrID`,`nrFamily`,`nrClient`,`nrAddress`,`nrHostname`,'
        . '`nrHostID`,`nrEnabled`,`nrState`,`nrMessage`,`nrUpdatedAt`';
    /**
     * Turns a table row into the shape the page and the daemon read.
     *
     * @param array $r the row
     *
     * @return array id, family, client, address, hostname, hostID (0 for
     *               none), enabled, state, message, updatedAt (null for none)
     */
    private function _shape(array $r)
    {
        return [
            'id' => (int)$r['nrID'],
            'family' => (string)$r['nrFamily'],
            'client' => (string)$r['nrClient'],
            'address' => (string)$r['nrAddress'],
            'hostname' => (string)$r['nrHostname'],
            'hostID' => (int)$r['nrHostID'],
            'enabled' => 1 === (int)$r['nrEnabled'],
            'state' => (string)$r['nrState'],
            'message' => (string)$r['nrMessage'],
            'updatedAt' => null === $r['nrUpdatedAt']
                ? null
                : (string)$r['nrUpdatedAt'],
        ];
    }
    /**
     * Stores a new reservation.
     *
     * A plain INSERT. A client or an address that is already reserved makes
     * the unique key refuse it, and the PDOException reaches the caller.
     *
     * @param array  $values the VALIDATED row, NetworkReservations::validate()
     * @param int    $hostID the FOG host the MAC matched, 0 for none
     * @param int    $userId the acting user's id, 0 when there is none
     * @param string $now    the storage-zone datetime; only a test passes it
     *
     * @return int the id of the new row
     */
    public function add(array $values, $hostID, $userId, $now = null)
    {
        $now = null === $now ? self::storageNow() : (string)$now;
        $db = self::$DB->link();
        $db->prepare(
            'INSERT INTO `networkReservations` (`nrFamily`,`nrClient`,'
            . '`nrAddress`,`nrHostname`,`nrHostID`,`nrCreatedBy`,`nrCreatedAt`)'
            . ' VALUES (?,?,?,?,?,?,?)'
        )->execute(
            [
                (string)$values['family'],
                (string)$values['client'],
                (string)$values['address'],
                (string)$values['hostname'],
                (int)$hostID > 0 ? (int)$hostID : null,
                (int)$userId > 0 ? (int)$userId : null,
                $now,
            ]
        );
        return (int)$db->lastInsertId();
    }
    /**
     * Changes a reservation, and makes it pending again.
     *
     * A plain UPDATE: a client or an address that another row holds is
     * refused by the unique key, and the PDOException reaches the caller.
     *
     * @param int    $id     the row id
     * @param array  $values the VALIDATED row
     * @param int    $hostID the FOG host the MAC matched, 0 for none
     * @param string $now    the storage-zone datetime; only a test passes it
     *
     * @return void
     */
    public function edit($id, array $values, $hostID, $now = null)
    {
        $now = null === $now ? self::storageNow() : (string)$now;
        self::$DB->link()->prepare(
            'UPDATE `networkReservations` SET `nrFamily` = ?,`nrClient` = ?,'
            . '`nrAddress` = ?,`nrHostname` = ?,`nrHostID` = ?,'
            . '`nrState` = ?,`nrMessage` = ?,`nrUpdatedAt` = '
            . self::NEXT_UPDATE . ' WHERE `nrID` = ?'
        )->execute(
            [
                (string)$values['family'],
                (string)$values['client'],
                (string)$values['address'],
                (string)$values['hostname'],
                (int)$hostID > 0 ? (int)$hostID : null,
                'pending',
                '',
                $now,
                $now,
                (int)$id,
            ]
        );
    }
    /**
     * Turns a reservation on or off, and makes it pending again.
     *
     * @param int    $id      the row id
     * @param bool   $enabled the new value
     * @param string $now     the storage-zone datetime; only a test passes it
     *
     * @return void
     */
    public function setEnabled($id, $enabled, $now = null)
    {
        $now = null === $now ? self::storageNow() : (string)$now;
        self::$DB->link()->prepare(
            'UPDATE `networkReservations` SET `nrEnabled` = ?,`nrState` = ?,'
            . '`nrMessage` = ?,`nrUpdatedAt` = ' . self::NEXT_UPDATE
            . ' WHERE `nrID` = ?'
        )->execute([$enabled ? 1 : 0, 'pending', '', $now, $now, (int)$id]);
    }
    /**
     * Deletes a reservation. The daemon drops it from the file.
     *
     * @param int $id the row id
     *
     * @return bool true when a row was deleted
     */
    public function remove($id)
    {
        $st = self::$DB->link()->prepare(
            'DELETE FROM `networkReservations` WHERE `nrID` = ?'
        );
        $st->execute([(int)$id]);
        return 1 === $st->rowCount();
    }
    /**
     * One reservation.
     *
     * @param int $id the row id
     *
     * @return array|null the _shape() of it, null when there is none
     */
    public function find($id)
    {
        $st = self::$DB->link()->prepare(
            'SELECT ' . self::COLUMNS . ' FROM `networkReservations`'
            . ' WHERE `nrID` = ?'
        );
        $st->execute([(int)$id]);
        $r = $st->fetch(\PDO::FETCH_ASSOC);
        $st->closeCursor();
        return false === $r ? null : $this->_shape($r);
    }
    /**
     * Every reservation, for the checks of a new or changed one.
     *
     * Not scoped: a duplicate is a duplicate whatever the user can see.
     *
     * @return array each the _shape() of a row
     */
    public function all()
    {
        $rows = (array)self::$DB
            ->query(
                'SELECT ' . self::COLUMNS . ' FROM `networkReservations`'
                . ' ORDER BY `nrID`'
            )
            ->fetch('', 'fetch_all')
            ->get();
        return array_map([$this, '_shape'], $rows);
    }
    /**
     * The enabled reservations, the ones the daemon writes to the file.
     *
     * @return array each the _shape() of a row, oldest first, at most
     *               MAX_ROWS
     */
    public function enabled()
    {
        $rows = (array)self::$DB
            ->query(
                'SELECT ' . self::COLUMNS . ' FROM `networkReservations`'
                . ' WHERE `nrEnabled` = 1 ORDER BY `nrID` LIMIT '
                . (int)self::MAX_ROWS
            )
            ->fetch('', 'fetch_all')
            ->get();
        return array_map([$this, '_shape'], $rows);
    }
    /**
     * Every reservation, with the FOG host it is linked to.
     *
     * The host is not shown to a user who may not see it: a site-scoped
     * administrator gets hostID 0, no name, and hostHidden set, as
     * NetworkLeaseManager::listing() does.
     *
     * @return array each the _shape() of a row, with hostName and hostHidden
     */
    public function listing()
    {
        $rows = (array)self::$DB
            ->query(
                'SELECT `r`.`nrID`,`r`.`nrFamily`,`r`.`nrClient`,'
                . '`r`.`nrAddress`,`r`.`nrHostname`,`r`.`nrHostID`,'
                . '`r`.`nrEnabled`,`r`.`nrState`,`r`.`nrMessage`,'
                . '`r`.`nrUpdatedAt`,`h`.`hostName`'
                . ' FROM `networkReservations` `r`'
                . ' LEFT JOIN `hosts` `h` ON `h`.`hostID` = `r`.`nrHostID`'
                . ' ORDER BY `r`.`nrFamily`,`r`.`nrID` LIMIT '
                . (int)self::MAX_ROWS
            )
            ->fetch('', 'fetch_all')
            ->get();
        $visible = null;
        if (!Authorization::isUnrestricted()) {
            $visible = array_flip(
                array_map('intval', (array)Route::getIds('host', false))
            );
        }
        $out = [];
        foreach ($rows as $r) {
            $row = $this->_shape($r);
            $id = $row['hostID'];
            $seen = $id > 0 && (null === $visible || isset($visible[$id]));
            $row['hostName'] = $seen ? (string)$r['hostName'] : '';
            $row['hostHidden'] = $id > 0 && !$seen;
            $row['hostID'] = $seen ? $id : 0;
            $out[] = $row;
        }
        return $out;
    }
    /**
     * Records what the daemon did with each row.
     *
     * A row is written only if its nrUpdatedAt is still the value the daemon
     * read at the start of its pass (a NULL-safe compare). An edit or a toggle
     * made since then sets nrUpdatedAt, so the row keeps the pending state
     * that edit gave it, and the next pass looks at it again.
     *
     * @param array $states id => ['state' => ..., 'message' => ...,
     *                      'updatedAt' => the value read, null for none]; the
     *                      state is applied, failed or pending
     *
     * @return int how many rows changed
     */
    public function setStates(array $states)
    {
        $st = self::$DB->link()->prepare(
            'UPDATE `networkReservations` SET `nrState` = ?,`nrMessage` = ?'
            . ' WHERE `nrID` = ? AND `nrUpdatedAt` <=> ?'
        );
        $changed = 0;
        foreach ($states as $id => $one) {
            if (!in_array($one['state'], ['pending', 'applied', 'failed'], true)) {
                throw new \InvalidArgumentException('state');
            }
            $st->execute(
                [
                    $one['state'],
                    substr((string)$one['message'], 0, self::MAX_MESSAGE),
                    (int)$id,
                    $one['updatedAt'] ?? null,
                ]
            );
            $changed += $st->rowCount();
        }
        return $changed;
    }
    /**
     * Which field a duplicate-key exception is about.
     *
     * @param \Throwable $e what add() or edit() threw
     *
     * @return string 'client' or 'address' for a duplicate of that key; ''
     *                for any other error
     */
    public static function duplicateField(\Throwable $e)
    {
        if (!$e instanceof \PDOException
            || 1062 !== (int)($e->errorInfo[1] ?? 0)
        ) {
            return '';
        }
        $text = (string)($e->errorInfo[2] ?? '');
        if (false !== strpos($text, 'nrClient')) {
            return 'client';
        }
        return false !== strpos($text, 'nrAddress') ? 'address' : '';
    }
}
