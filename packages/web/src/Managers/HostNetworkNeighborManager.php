<?php
/**
 * The hostNetworkNeighbor manager.
 *
 * PHP version 7.4+
 *
 * @category NetworkDiscovery
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Base\FOGManagerController;
use FOG\Items\HostNetworkNeighbor;

/**
 * The hostNetworkNeighbor manager.
 *
 * @category NetworkDiscovery
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class HostNetworkNeighborManager extends FOGManagerController
{
    /**
     * The base table name.
     *
     * @var string
     */
    public $tablename = 'hostNetworkNeighbor';
    /**
     * Replace the network discovery rows of one host with a new report.
     *
     * The delete and the inserts run in one transaction, so a reader never
     * sees the host with no rows, and a failed insert keeps the old report.
     *
     * @param int    $hostID the host id
     * @param array  $rows   the rows, keyed by common name
     * @param string $date   the report date, Y-m-d H:i:s
     *
     * @return void
     */
    public static function replaceForHost(int $hostID, array $rows, string $date)
    {
        self::$DB->transaction(
            function () use ($hostID, $rows, $date) {
                self::$DB->query(
                    'DELETE FROM `hostNetworkNeighbor` WHERE `hnnHostID` = :host',
                    [],
                    [':host' => $hostID]
                );
                foreach ($rows as $row) {
                    $Item = new HostNetworkNeighbor();
                    foreach ($row as $field => $value) {
                        $Item->set($field, $value);
                    }
                    $Item->set('hostID', $hostID);
                    $Item->set('date', $date);
                    if (!$Item->save()) {
                        throw new \RuntimeException(
                            'network neighbor row save failed'
                        );
                    }
                }
            }
        );
    }
}
