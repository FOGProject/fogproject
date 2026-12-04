<?php
/**
 * Network DNS record manager.
 *
 * PHP version 7.4+
 *
 * @category NetworkDnsRecordManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

/**
 * Network DNS record manager.
 *
 * Two jobs. The DNS Records page stores and reads records with add(), edit(),
 * setEnabled(), remove() and listing(). FOGNetworkServices (root, on the
 * master node) reads the enabled rows with enabled() and records what happened
 * with setStates().
 *
 * NO UPSERT. The table has a unique key on (type, name). add() and edit() are
 * plain INSERT and UPDATE, never ON DUPLICATE KEY UPDATE or REPLACE, so a
 * duplicate is an exception the page shows (duplicateField()) and it can never
 * overwrite another row.
 *
 * @category NetworkDnsRecordManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NetworkDnsRecordManager extends NetworkRowManager
{
    /**
     * The table name.
     *
     * @var string
     */
    public $tablename = 'networkDnsRecords';
    /**
     * The most records the daemon writes. The installer reads 4096.
     *
     * @var int
     */
    const MAX_ROWS = 4096;
    /**
     * The column prefix of the table.
     *
     * @var string
     */
    const PREFIX = 'ndr';
    /**
     * The columns of a read.
     *
     * @var string
     */
    const COLUMNS = '`ndrID`,`ndrType`,`ndrName`,`ndrValue`,`ndrValue6`,'
        . '`ndrEnabled`,`ndrState`,`ndrMessage`,`ndrUpdatedAt`';
    /**
     * The order of a read: hosts, then cnames, then forwards, so the daemon
     * checks a cname after the host record it points at.
     *
     * @var string
     */
    const ORDER = "FIELD(`ndrType`,'host','cname','forward'),`ndrName`,`ndrID`";
    /**
     * Turns a table row into the shape the page and the daemon read.
     *
     * @param array $r the row
     *
     * @return array id, type, name, value, value6, enabled, state, message,
     *               updatedAt (null for none)
     */
    protected function _shape(array $r)
    {
        return [
            'id' => (int)$r['ndrID'],
            'type' => (string)$r['ndrType'],
            'name' => (string)$r['ndrName'],
            'value' => (string)$r['ndrValue'],
            'value6' => (string)$r['ndrValue6'],
            'enabled' => 1 === (int)$r['ndrEnabled'],
            'state' => (string)$r['ndrState'],
            'message' => (string)$r['ndrMessage'],
            'updatedAt' => null === $r['ndrUpdatedAt']
                ? null
                : (string)$r['ndrUpdatedAt'],
        ];
    }
    /**
     * Stores a new record.
     *
     * A plain INSERT. A name that is already in use for the type makes the
     * unique key refuse it, and the PDOException reaches the caller.
     *
     * @param array  $values the VALIDATED row, NetworkDnsRecords::validate()
     * @param int    $userId the acting user's id, 0 when there is none
     * @param string $now    the storage-zone datetime; only a test passes it
     *
     * @return int the id of the new row
     */
    public function add(array $values, $userId, $now = null)
    {
        $now = null === $now ? self::storageNow() : (string)$now;
        $db = self::$DB->link();
        $db->prepare(
            'INSERT INTO `networkDnsRecords` (`ndrType`,`ndrName`,'
            . '`ndrValue`,`ndrValue6`,`ndrCreatedBy`,`ndrCreatedAt`)'
            . ' VALUES (?,?,?,?,?,?)'
        )->execute(
            [
                (string)$values['type'],
                (string)$values['name'],
                (string)$values['value'],
                (string)$values['value6'],
                (int)$userId > 0 ? (int)$userId : null,
                $now,
            ]
        );
        return (int)$db->lastInsertId();
    }
    /**
     * Changes a record, and makes it pending again.
     *
     * A plain UPDATE: a name that another row holds is refused by the unique
     * key, and the PDOException reaches the caller.
     *
     * @param int    $id     the row id
     * @param array  $values the VALIDATED row
     * @param string $now    the storage-zone datetime; only a test passes it
     *
     * @return void
     */
    public function edit($id, array $values, $now = null)
    {
        $now = null === $now ? self::storageNow() : (string)$now;
        self::$DB->link()->prepare(
            'UPDATE `networkDnsRecords` SET `ndrType` = ?,`ndrName` = ?,'
            . '`ndrValue` = ?,`ndrValue6` = ?,'
            . '`ndrState` = ?,`ndrMessage` = ?,`ndrUpdatedAt` = '
            . self::_nextUpdate() . ' WHERE `ndrID` = ?'
        )->execute(
            [
                (string)$values['type'],
                (string)$values['name'],
                (string)$values['value'],
                (string)$values['value6'],
                'pending',
                '',
                $now,
                $now,
                (int)$id,
            ]
        );
    }
    /**
     * Every record, for the checks of a new or changed one.
     *
     * Not scoped: a duplicate is a duplicate whatever the user can see.
     *
     * @param int $limit the most rows to read; 0 for every row
     *
     * @return array each the _shape() of a row
     */
    public function all(int $limit = 0)
    {
        $rows = (array)self::$DB
            ->query(
                'SELECT ' . self::COLUMNS . ' FROM `networkDnsRecords`'
                . ' ORDER BY ' . self::ORDER
                . ($limit > 0 ? ' LIMIT ' . $limit : '')
            )
            ->fetch('', 'fetch_all')
            ->get();
        return array_map([$this, '_shape'], $rows);
    }
    /**
     * The enabled records, the ones the daemon writes to the file.
     *
     * @return array each the _shape() of a row, hosts first, at most MAX_ROWS
     */
    public function enabled()
    {
        $rows = (array)self::$DB
            ->query(
                'SELECT ' . self::COLUMNS . ' FROM `networkDnsRecords`'
                . ' WHERE `ndrEnabled` = 1 ORDER BY ' . self::ORDER
                . ' LIMIT ' . (int)self::MAX_ROWS
            )
            ->fetch('', 'fetch_all')
            ->get();
        return array_map([$this, '_shape'], $rows);
    }
    /**
     * Every record, for the page.
     *
     * @return array each the _shape() of a row, at most MAX_ROWS
     */
    public function listing()
    {
        return $this->all((int)self::MAX_ROWS);
    }
    /**
     * Which field a duplicate-key exception is about.
     *
     * @param \Throwable $e what add() or edit() threw
     *
     * @return string 'name' for a duplicate of the (type, name) key; '' for
     *                any other error
     */
    public static function duplicateField(\Throwable $e)
    {
        $text = self::_duplicateText($e);
        return false !== strpos($text, 'ndrTypeName') ? 'name' : '';
    }
}
