<?php
/**
 * A prepared statement that reports how many rows it changed.
 *
 * PHP version 7.4+
 *
 * @category WatchedStatement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Db;

/**
 * A prepared statement that reports how many rows it changed.
 *
 * PDODB::watchChanges() makes the connection use it. PDODB::query() and the
 * code that prepares on PDODB::link() then both report here.
 *
 * @category WatchedStatement
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class WatchedStatement extends \PDOStatement
{
    /**
     * PDO makes the statement. It refuses a class with a public constructor.
     */
    protected function __construct()
    {
    }

    /**
     * Runs the statement.
     *
     * @param array|null $params The values.
     *
     * @throws \PDOException when the server refuses it.
     *
     * @return bool
     */
    #[\ReturnTypeWillChange]
    public function execute($params = null)
    {
        try {
            $done = null === $params ? parent::execute() : parent::execute($params);
        } catch (\PDOException $e) {
            PDODB::sawStatement((string)$this->queryString, 0, $e);
            throw $e;
        }
        if ($done) {
            PDODB::sawStatement((string)$this->queryString, $this->rowCount());
        }

        return $done;
    }
}
