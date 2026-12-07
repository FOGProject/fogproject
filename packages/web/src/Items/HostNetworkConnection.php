<?php
/**
 * One continuous connection of a host's network adapter (#2477).
 *
 * PHP version 7.4+
 *
 * @category NetworkDiscovery
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * One continuous connection of a host's network adapter (#2477).
 *
 * hostNetworkNeighbor keeps only the last Network Discovery report. This
 * table keeps where each adapter was connected before. The key of a row is
 * the lower-case MAC, the heard flag, the chassis ID and the port ID. A
 * report with the same key moves lastSeen; a new key adds a row
 * (HostNetworkNeighborManager::replaceForHost()). heard is 1 when the row
 * heard a neighbor (HostNetworkNeighbor::hasNeighbor()).
 *
 * The switch sends the LLDP text, so every value is untrusted display data.
 *
 * @category NetworkDiscovery
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class HostNetworkConnection extends FOGController
{
    /**
     * The hostNetworkConnection table.
     *
     * @var string
     */
    protected $databaseTable = 'hostNetworkConnection';
    /**
     * The hostNetworkConnection fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'hncID',
        'hostID' => 'hncHostID',
        'interface' => 'hncInterface',
        'mac' => 'hncMAC',
        'heard' => 'hncHeard',
        'chassisID' => 'hncChassisID',
        'sysName' => 'hncSysName',
        'portID' => 'hncPortID',
        'portDescr' => 'hncPortDescr',
        'pvid' => 'hncPVID',
        'vlans' => 'hncVLANs',
        'speed' => 'hncSpeed',
        'firstSeen' => 'hncFirstSeen',
        'lastSeen' => 'hncLastSeen'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'hostID',
        'mac',
        'firstSeen',
        'lastSeen'
    ];
    /**
     * These end in "id" but are not row ids. chassisID and portID are LLDP
     * text, and pvid is a VLAN number that may be NULL. Without this,
     * save() would read them as foreign keys: it would refuse the text and
     * rewrite a PVID it does not like.
     *
     * @var array
     */
    protected $databaseFieldsNotInt = [
        'chassisID',
        'portID',
        'pvid'
    ];
}
