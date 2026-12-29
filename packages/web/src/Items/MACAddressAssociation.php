<?php
/**
 * MAC Address associations
 *
 * PHP version 7.4+
 *
 * @category MACAddressAssociation
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * MAC Address associations
 *
 * @category MACAddressAssociation
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class MACAddressAssociation extends FOGController
{
    /**
     * The database table associated for this class
     *
     * @var string
     */
    protected $databaseTable = 'hostMAC';
    /**
     * The fields the table contains and commonizing names
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'hmID',
        'hostID' => 'hmHostID',
        'mac' => 'hmMAC',
        'description' => 'hmDesc',
        'pending' => 'hmPending',
        'primary' => 'hmPrimary',
        'clientIgnore' => 'hmIgnoreClient',
        'imageIgnore' => 'hmIgnoreImaging'
    ];
    /**
     * The fields required for the db
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'hostID',
        'mac'
    ];
    /**
     * Additional fields
     *
     * @var array
     */
    protected $additionalFields = [
        'host'
    ];
    /**
     * Stores the MAC, unless a temporary maintenance host holds it.
     *
     * @throws \RuntimeException 409 for a reserved MAC
     *
     * @return bool|object
     */
    public function save()
    {
        return Host::withUnreservedMacs([$this->get('mac')], function () {
            return parent::save();
        });
    }
    /**
     * Returns the host associated
     *
     * @return object
     */
    public function getHost()
    {
        if (!array_key_exists('host', $this->data)) {
            $this->set('host', new Host($this->get('hostID')));
        }
        return $this->get('host');
    }
    /**
     * Returns if mac is pending
     *
     * @return bool
     */
    public function isPending()
    {
        return (bool)$this->get('pending');
    }
    /**
     * Returns if mac is ignored for the client
     *
     * @return bool
     */
    public function isClientIgnored()
    {
        return (bool)$this->get('clientIgnore');
    }
    /**
     * Returns if mac is ignored for imaging
     *
     * @return bool
     */
    public function isImageIgnored()
    {
        return (bool)$this->get('imageIgnore');
    }
    /**
     * Returns if mac is primary
     *
     * @return bool
     */
    public function isPrimary()
    {
        return (bool)$this->get('primary')
            && !$this->get('pending');
    }
}
