<?php
/**
 * Network row manager.
 *
 * PHP version 7.4+
 *
 * @category NetworkRowManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Base\FOGManagerController;

/**
 * Network row manager.
 *
 * The part the network managers share: the tables that FOGNetworkServices
 * (root, on the master node) reads and writes state back to. Each row has an
 * id, an enabled flag, a state (pending, applied or failed), a message and an
 * updatedAt, in columns that share one prefix. The methods here differ between
 * the managers only by that prefix and by the table, so a subclass names them
 * and keeps what is its own: the field list, add(), edit(), the reads and
 * duplicateField().
 *
 * A subclass sets $tablename, PREFIX and COLUMNS. The base values are
 * placeholders that a subclass must replace.
 *
 * @category NetworkRowManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
abstract class NetworkRowManager extends FOGManagerController
{
    /**
     * The table name. A subclass replaces it.
     *
     * @var string
     */
    public $tablename = '';
    /**
     * The column nXMessage is varchar(1024).
     *
     * @var int
     */
    const MAX_MESSAGE = 1024;
    /**
     * The column prefix of the table, such as nr.
     *
     * @var string
     */
    const PREFIX = '';
    /**
     * The columns of a read.
     *
     * @var string
     */
    const COLUMNS = '';
    /**
     * The new UpdatedAt of an edit, with two placeholders, both the time of
     * the edit. It is always later than the old value, even for a second edit
     * in the same second, so setStates() can tell that the row changed since
     * the daemon read it.
     *
     * @return string the SQL expression
     */
    protected static function _nextUpdate()
    {
        $c = '`' . static::PREFIX . 'UpdatedAt`';
        return 'IF(' . $c . ' >= ?, ' . $c . ' + INTERVAL 1 SECOND, ?)';
    }
    /**
     * Turns a table row into the shape the page and the daemon read.
     *
     * @param array $r the row
     *
     * @return array the shape of the row
     */
    abstract protected function _shape(array $r);
    /**
     * Turns a row on or off, and makes it pending again.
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
        $p = static::PREFIX;
        self::$DB->link()->prepare(
            'UPDATE `' . $this->tablename . '` SET `' . $p . 'Enabled` = ?,`'
            . $p . 'State` = ?,`' . $p . 'Message` = ?,`' . $p
            . 'UpdatedAt` = ' . static::_nextUpdate()
            . ' WHERE `' . $p . 'ID` = ?'
        )->execute([$enabled ? 1 : 0, 'pending', '', $now, $now, (int)$id]);
    }
    /**
     * Deletes a row. The daemon drops it from the file.
     *
     * @param int $id the row id
     *
     * @return bool true when a row was deleted
     */
    public function remove($id)
    {
        $st = self::$DB->link()->prepare(
            'DELETE FROM `' . $this->tablename . '` WHERE `'
            . static::PREFIX . 'ID` = ?'
        );
        $st->execute([(int)$id]);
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
            'SELECT ' . static::COLUMNS . ' FROM `' . $this->tablename . '`'
            . ' WHERE `' . static::PREFIX . 'ID` = ?'
        );
        $st->execute([(int)$id]);
        $r = $st->fetch(\PDO::FETCH_ASSOC);
        $st->closeCursor();
        return false === $r ? null : $this->_shape($r);
    }
    /**
     * Records what the daemon did with each row.
     *
     * A row is written only if its UpdatedAt is still the value the daemon
     * read at the start of its pass (a NULL-safe compare). An edit or a toggle
     * made since then sets UpdatedAt, so the row keeps the pending state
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
        $p = static::PREFIX;
        $st = self::$DB->link()->prepare(
            'UPDATE `' . $this->tablename . '` SET `' . $p . 'State` = ?,`'
            . $p . 'Message` = ? WHERE `' . $p . 'ID` = ? AND `' . $p
            . 'UpdatedAt` <=> ?'
        );
        $changed = 0;
        foreach ($states as $id => $one) {
            if (!in_array($one['state'], ['pending', 'applied', 'failed'], true)) {
                throw new \InvalidArgumentException('state');
            }
            $st->execute(
                [
                    $one['state'],
                    mb_substr((string)$one['message'], 0, static::MAX_MESSAGE),
                    (int)$id,
                    $one['updatedAt'] ?? null,
                ]
            );
            $changed += $st->rowCount();
        }
        return $changed;
    }
    /**
     * The text of a duplicate-key exception.
     *
     * @param \Throwable $e what add() or edit() threw
     *
     * @return string the error text of a duplicate key (MySQL 1062); '' for
     *                any other error
     */
    protected static function _duplicateText(\Throwable $e)
    {
        if (!$e instanceof \PDOException
            || 1062 !== (int)($e->errorInfo[1] ?? 0)
        ) {
            return '';
        }
        return (string)($e->errorInfo[2] ?? '');
    }
}
