<?php
/**
 * The connection to the database server, which reports what bypasses query().
 *
 * PHP version 7.4+
 *
 * @category WatchedConnection
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Db;

/**
 * The connection to the database server, which reports what bypasses query().
 *
 * Code that takes PDODB::link() can write with exec() and use the transaction
 * methods of PDO. This class tells PDODB about both. A prepared statement
 * reports itself: see WatchedStatement. PDO::query() is for reads.
 *
 * @category WatchedConnection
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class WatchedConnection extends \PDO
{
    /**
     * Runs a statement.
     *
     * @param string $statement The SQL.
     *
     * @throws \PDOException when the server refuses it.
     *
     * @return int|false
     */
    #[\ReturnTypeWillChange]
    public function exec($statement)
    {
        try {
            $rows = parent::exec($statement);
        } catch (\PDOException $e) {
            PDODB::sawStatement((string)$statement, 0, $e);
            throw $e;
        }
        PDODB::sawStatement((string)$statement, (int)$rows);

        return $rows;
    }

    /**
     * Opens a transaction.
     *
     * @return bool
     */
    #[\ReturnTypeWillChange]
    public function beginTransaction()
    {
        $done = parent::beginTransaction();
        PDODB::sawStatement('START TRANSACTION', 0);

        return $done;
    }

    /**
     * Commits the open transaction.
     *
     * @throws \PDOException when the server refuses it.
     *
     * @return bool
     */
    #[\ReturnTypeWillChange]
    public function commit()
    {
        try {
            $done = parent::commit();
        } catch (\PDOException $e) {
            PDODB::sawStatement('COMMIT', 0, $e);
            throw $e;
        }
        PDODB::sawStatement('COMMIT', 0);

        return $done;
    }

    /**
     * Rolls the open transaction back.
     *
     * @return bool
     */
    #[\ReturnTypeWillChange]
    public function rollBack()
    {
        $done = parent::rollBack();
        PDODB::sawStatement('ROLLBACK', 0);

        return $done;
    }
}
