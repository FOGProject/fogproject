<?php
/**
 * One network adapter of a host, and the switch it heard (#2480).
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

use FOG\Auth\Authorization;
use FOG\Base\FOGController;

/**
 * One network adapter of a host, and the switch it heard (#2480).
 *
 * The Network Discovery task makes FOS listen for LLDP on each network
 * adapter and post what it heard. Each row is one (interface, neighbor)
 * pair. An interface that heard nothing gets one row with empty switch
 * fields. Each accepted report replaces the rows of the host, so the table
 * holds the last report and no history.
 *
 * The endpoint has no credential, so this class holds the rules that decide
 * what it accepts. They are static and take plain values, so a test can
 * drive the real code without a database. The switch sends the LLDP text,
 * so every value is untrusted display data. Nothing reads it to make a
 * decision.
 *
 * @category NetworkDiscovery
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class HostNetworkNeighbor extends FOGController
{
    /**
     * The largest decoded report body accepted, in bytes.
     */
    const MAX_BODY = 262144;
    /**
     * The longest posted `netdiscovery` field accepted, before it is
     * decoded. It is the base64 length of MAX_BODY: 4 * ceil(262144 / 3).
     * A longer field cannot decode to a body within MAX_BODY, so the
     * service refuses it without decoding it. A constant expression cannot
     * call ceil(), so the test pins the formula.
     */
    const MAX_RAW = 349528;
    /**
     * The most interfaces one report stores. More are dropped.
     */
    const MAX_INTERFACES = 64;
    /**
     * The most neighbors stored for one interface. More are dropped.
     */
    const MAX_NEIGHBORS = 8;
    /**
     * The largest number an int(11) column holds. A larger speed or PVID
     * is stored as NULL, so it cannot fail the insert.
     */
    const MAX_NUMBER = 2147483647;
    /**
     * The widest each text column is, in characters.
     */
    const MAX_INTERFACE = 32;
    const MAX_MAC = 17;
    const MAX_DUPLEX = 8;
    const MAX_PROTOCOL = 16;
    const MAX_CHASSIS_ID = 255;
    const MAX_SYS_NAME = 255;
    const MAX_MGMT_IP = 64;
    const MAX_PORT_ID = 255;
    const MAX_PORT_DESCR = 255;
    const MAX_VLANS = 255;
    /**
     * The fields a neighbor fills. A row with all of them empty is an
     * interface that heard no LLDP.
     */
    const NEIGHBOR_FIELDS = [
        'protocol',
        'chassisID',
        'sysName',
        'mgmtIP',
        'portID',
        'portDescr',
        'pvid',
        'vlans',
        'autoneg'
    ];
    /**
     * The hostNetworkNeighbor table.
     *
     * @var string
     */
    protected $databaseTable = 'hostNetworkNeighbor';
    /**
     * The hostNetworkNeighbor fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'hnnID',
        'hostID' => 'hnnHostID',
        'interface' => 'hnnInterface',
        'mac' => 'hnnMAC',
        'speed' => 'hnnSpeed',
        'duplex' => 'hnnDuplex',
        'protocol' => 'hnnProtocol',
        'chassisID' => 'hnnChassisID',
        'sysName' => 'hnnSysName',
        'mgmtIP' => 'hnnMgmtIP',
        'portID' => 'hnnPortID',
        'portDescr' => 'hnnPortDescr',
        'pvid' => 'hnnPVID',
        'vlans' => 'hnnVLANs',
        'autoneg' => 'hnnAutoneg',
        'date' => 'hnnDate'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'hostID',
        'interface',
        'mac'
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
    /**
     * Read the Network Discovery report that FOS posts.
     *
     * Returns null when the text is not JSON or has no Interfaces list: the
     * caller then changes nothing. Otherwise returns the rows to store,
     * keyed by common name, which may be an empty list. An interface with
     * no Name or no Mac is skipped. An interface with no neighbor gets one
     * row with empty switch fields. A neighbor with no value at all is
     * skipped, so that row is the only one with every switch field empty.
     * Text is cleaned and cut to its column width. A speed or a PVID that
     * is not a number, is negative, or does not fit the column is NULL.
     * At most MAX_INTERFACES interfaces and MAX_NEIGHBORS neighbors per
     * interface are kept.
     *
     * PHP cannot decode a key that starts with a NUL byte as an object
     * property, so such a report counts as invalid JSON. No key in the
     * report comes from switch data, so FOS never sends one.
     *
     * @param string $json the report FOS posted, decoded
     *
     * @return array|null
     */
    public static function parse(string $json): ?array
    {
        // Decoded as objects, because only that tells {} from []: a JSON
        // list is the one thing that decodes to a PHP array, and a JSON
        // object decodes to an object. Each entry is read as an array once
        // its own shape is checked.
        $data = json_decode($json);
        if (!is_object($data)
            || !isset($data->Interfaces)
            || !is_array($data->Interfaces)
        ) {
            return null;
        }
        $rows = [];
        $interfaces = 0;
        foreach ($data->Interfaces as $interface) {
            if ($interfaces >= self::MAX_INTERFACES) {
                break;
            }
            if (!is_object($interface)) {
                continue;
            }
            $interface = get_object_vars($interface);
            $name = HostDiskHealth::cleanText(
                $interface['Name'] ?? null,
                self::MAX_INTERFACE
            );
            $mac = HostDiskHealth::cleanText(
                $interface['Mac'] ?? null,
                self::MAX_MAC
            );
            if ('' === $name || '' === $mac) {
                continue;
            }
            $interfaces++;
            $link = [
                'interface' => $name,
                'mac' => $mac,
                'speed' => self::_number($interface['SpeedMbps'] ?? null),
                'duplex' => HostDiskHealth::cleanText(
                    $interface['Duplex'] ?? null,
                    self::MAX_DUPLEX
                )
            ];
            $neighbors = $interface['Neighbors'] ?? null;
            $kept = 0;
            foreach (is_array($neighbors) ? $neighbors : [] as $neighbor) {
                if ($kept >= self::MAX_NEIGHBORS) {
                    break;
                }
                if (!is_object($neighbor)) {
                    continue;
                }
                $fields = self::_neighbor(get_object_vars($neighbor));
                if (!self::hasNeighbor($fields)) {
                    continue;
                }
                $rows[] = $link + $fields;
                $kept++;
            }
            if (0 === $kept) {
                $rows[] = $link + self::_neighbor([]);
            }
        }
        return $rows;
    }
    /**
     * Decide whether a report is accepted, and build the rows to store.
     *
     * The endpoint has no credential. The host must have a Network
     * Discovery task that has checked in, which is the In-Progress state.
     * The host id comes from what the server resolved for the posted MAC,
     * never from a posted field. The caller does not tell the client why it
     * was refused, and writes no log line for it. The reason is for a test
     * and a debugger.
     *
     * @param object|null $Host the host found for the posted MAC
     * @param string      $body the decoded report body
     * @param array       $rows the rows to store, keyed by common name
     *
     * @return string the reason for a refusal, or '' when accepted
     */
    public static function refusal($Host, string $body, array &$rows = []): string
    {
        $rows = [];
        if (!$Host || !$Host->isValid()) {
            return 'Unknown host';
        }
        $Task = $Host->get('task');
        if (!$Task || !$Task->isValid()) {
            return 'No active task for this host';
        }
        if (TaskType::NETWORK_DISCOVERY !== (int)$Task->get('typeID')) {
            return 'The task type does not report network discovery';
        }
        if (TaskState::getProgressState() != $Task->get('stateID')) {
            return 'The task has not checked in';
        }
        if (strlen($body) > self::MAX_BODY) {
            return 'The report is too large';
        }
        $parsed = self::parse($body);
        if (null === $parsed) {
            return 'The report has no interface list';
        }
        $hostID = (int)$Host->get('id');
        foreach ($parsed as &$row) {
            $row['hostID'] = $hostID;
        }
        unset($row);
        $rows = $parsed;
        return '';
    }
    /**
     * Whether a row holds a neighbor, or is an interface that heard no
     * LLDP. Takes a parsed row, or a row the host tab read back, keyed by
     * common name.
     *
     * @param array $row the row
     *
     * @return bool
     */
    public static function hasNeighbor(array $row): bool
    {
        foreach (self::NEIGHBOR_FIELDS as $field) {
            $value = $row[$field] ?? null;
            if (null !== $value && '' !== $value) {
                return true;
            }
        }
        return false;
    }
    /**
     * Whether the signed-in user may see a host's switch data. Only a user
     * who can already see it, on the host tab (host.view) or on Network
     * Topology (settings.view), gets it on another page.
     *
     * @return bool
     */
    public static function canViewLinks(): bool
    {
        return Authorization::can('host.view')
            || Authorization::can('settings.view');
    }
    /**
     * The four link fields of one host, as the session page and the speed
     * split dialog show them. A null row, a host with no discovery yet,
     * gets "Not discovered" and three empty fields.
     *
     * @param array|null $row The row HostNetworkNeighborManager::sessionLinks()
     *                        chose, or null.
     *
     * @return array switch, port, linkSpeed and vlan, all strings
     */
    public static function linkFields(?array $row): array
    {
        if (null === $row) {
            return [
                'switch' => _('Not discovered'),
                'port' => '',
                'linkSpeed' => '',
                'vlan' => ''
            ];
        }
        return [
            'switch' => self::switchLabel($row),
            'port' => (string)($row['portID'] ?? ''),
            'linkSpeed' => self::speedLabel($row['speed'] ?? null),
            'vlan' => self::vlanLabel($row['pvid'] ?? null, $row['vlans'] ?? '')
        ];
    }
    /**
     * Show a stored link speed, in Mbps. Empty when FOS did not report one.
     *
     * @param mixed $speed the stored speed
     *
     * @return string
     */
    public static function speedLabel($speed): string
    {
        if (null === $speed || '' === $speed) {
            return '';
        }
        return sprintf(_('%d Mbps'), (int)$speed);
    }
    /**
     * Show the stored VLANs: the PVID, then the VLAN list in brackets.
     * Either part alone when the other is missing. Empty when both are.
     *
     * @param mixed $pvid  the stored PVID, or null
     * @param mixed $vlans the stored VLAN list
     *
     * @return string
     */
    public static function vlanLabel($pvid, $vlans): string
    {
        $pvid = null === $pvid || '' === $pvid ? '' : (string)(int)$pvid;
        $vlans = (string)$vlans;
        if ('' === $pvid || '' === $vlans) {
            return $pvid . $vlans;
        }
        return sprintf('%s (%s)', $pvid, $vlans);
    }
    /**
     * Show the switch of a row: "No LLDP heard" when it heard nothing, else
     * the switch name, else the chassis ID, else "Unknown switch" for a
     * neighbor that sent neither (for example only Autoneg).
     *
     * Takes a row keyed by common name. A history row carries its stored
     * `heard` flag; any other row is tested with hasNeighbor().
     *
     * @param array $row the row
     *
     * @return string
     */
    public static function switchLabel(array $row): string
    {
        $heard = array_key_exists('heard', $row)
            ? 0 !== (int)$row['heard']
            : self::hasNeighbor($row);
        if (!$heard) {
            return _('No LLDP heard');
        }
        foreach (['sysName', 'chassisID'] as $field) {
            if ('' !== (string)($row[$field] ?? '')) {
                return (string)$row[$field];
            }
        }
        return _('Unknown switch');
    }
    /**
     * The neighbor fields of one row, cleaned. An empty neighbor gives the
     * empty fields of an interface that heard no LLDP.
     *
     * @param array $neighbor one entry of an interface's Neighbors list
     *
     * @return array
     */
    private static function _neighbor(array $neighbor): array
    {
        $autoneg = $neighbor['Autoneg'] ?? null;
        return [
            'protocol' => HostDiskHealth::cleanText(
                $neighbor['Protocol'] ?? null,
                self::MAX_PROTOCOL
            ),
            'chassisID' => HostDiskHealth::cleanText(
                $neighbor['ChassisId'] ?? null,
                self::MAX_CHASSIS_ID
            ),
            'sysName' => HostDiskHealth::cleanText(
                $neighbor['SysName'] ?? null,
                self::MAX_SYS_NAME
            ),
            'mgmtIP' => HostDiskHealth::cleanText(
                $neighbor['MgmtIp'] ?? null,
                self::MAX_MGMT_IP
            ),
            'portID' => HostDiskHealth::cleanText(
                $neighbor['PortId'] ?? null,
                self::MAX_PORT_ID
            ),
            'portDescr' => HostDiskHealth::cleanText(
                $neighbor['PortDescr'] ?? null,
                self::MAX_PORT_DESCR
            ),
            'pvid' => self::_number($neighbor['Pvid'] ?? null),
            'vlans' => HostDiskHealth::cleanText(
                $neighbor['Vlans'] ?? null,
                self::MAX_VLANS
            ),
            'autoneg' => is_bool($autoneg) ? (int)$autoneg : null
        ];
    }
    /**
     * Read a reported number. A value that is not a number, is negative,
     * or does not fit an int(11) column is null.
     *
     * @param mixed $value the reported value
     *
     * @return int|null
     */
    private static function _number($value): ?int
    {
        if (is_bool($value) || !is_numeric($value)) {
            return null;
        }
        $number = (float)$value;
        if ($number < 0 || $number > self::MAX_NUMBER) {
            return null;
        }
        return (int)$number;
    }
}
