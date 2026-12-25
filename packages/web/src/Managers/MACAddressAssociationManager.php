<?php
/**
 * MAC association manager mass management class.
 *
 * PHP version 7.4+
 *
 * @category MACAddressAssociationManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Managers;

use FOG\Base\FOGManagerController;
use FOG\Items\Host;

/**
 * MAC association manager mass management class.
 *
 * @category MACAddressAssociationManager
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class MACAddressAssociationManager extends FOGManagerController
{
    /**
     * The base table name.
     *
     * @var string
     */
    public $tablename = 'hostMAC';
    /**
     * Stores the MACs, unless a temporary maintenance host holds one of them.
     *
     * @param array  $fields the fields to insert
     * @param array  $values the rows
     * @param string $table  the table to write to, null for hostMAC
     *
     * @throws \RuntimeException 409 for a reserved MAC
     *
     * @return array
     */
    public function insertBatch($fields, $values, $table = null)
    {
        $at = array_search('mac', (array)$fields, true);
        $macs = false === $at || null !== $table ? [] : array_column((array)$values, $at);

        return Host::withUnreservedMacs($macs, function () use ($fields, $values, $table) {
            return parent::insertBatch($fields, $values, $table);
        });
    }
}
