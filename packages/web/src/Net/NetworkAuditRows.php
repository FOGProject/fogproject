<?php
/**
 * The audit rows of the Network pages (#2313).
 *
 * The Network pages and the network profile import write the same audit rows
 * for the same change. One builder per object type keeps the two from
 * drifting. Each method returns the array for Audit::record() and writes
 * nothing, so a test can pin the exact shape.
 *
 * PHP version 7.4+
 *
 * @category NetworkAuditRows
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

use FOG\Audit\Audit;

/**
 * The audit rows of the Network pages.
 *
 * @category NetworkAuditRows
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NetworkAuditRows
{
    /**
     * A change to a DHCP scope or a reservation (settings.edit).
     *
     * @param string $type    the event type, such as netscope.added
     * @param int    $subject the row id
     * @param string $label   dhcp scope or dhcp reservation
     * @param string $text    the detail
     *
     * @return array
     */
    public static function setting($type, $subject, $label, $text)
    {
        return [
            'type' => $type,
            'subjectType' => 'setting',
            'subjectID' => $subject,
            'subjectLabel' => $label,
            'permission' => 'settings.edit',
            'text' => mb_substr($text, 0, Audit::MAX_DETAIL),
            'renderable' => 1
        ];
    }
    /**
     * A change to a local DNS record (network.dns, the permission of the
     * DNS Records page).
     *
     * @param string $type    the event type, such as netdnsrecord.added
     * @param int    $subject the row id
     * @param string $text    the detail
     *
     * @return array
     */
    public static function dnsRecord($type, $subject, $text)
    {
        return [
            'type' => $type,
            'subjectType' => 'setting',
            'subjectID' => $subject,
            'subjectLabel' => 'dns record',
            'permission' => 'network.dns',
            'text' => mb_substr($text, 0, Audit::MAX_DETAIL),
            'renderable' => 1
        ];
    }
    /**
     * A network settings request.
     *
     * @param int   $id     the request id
     * @param array $values NetworkSettings::validate() values
     *
     * @return array
     */
    public static function settingsRequested($id, array $values)
    {
        return [
            'type' => 'netsettings.requested',
            'subjectType' => 'setting',
            'subjectID' => $id,
            'subjectLabel' => 'network settings',
            'permission' => 'settings.edit',
            'text' => substr(
                (string)json_encode($values),
                0,
                Audit::MAX_DETAIL
            ),
            'renderable' => 1
        ];
    }
    /**
     * A VLAN request or its refusal (network.vlan).
     *
     * @param string $type    Audit::VLAN_REQUESTED or Audit::VLAN_REFUSED
     * @param array  $row     id, parent, vid; [] when the row is not known
     * @param string $text    the detail
     * @param string $outcome Audit::ALLOWED or Audit::DENIED
     *
     * @return array
     */
    public static function vlan($type, array $row, $text, $outcome)
    {
        return [
            'type' => $type,
            'subjectType' => 'networkVlan',
            'subjectID' => (int)($row['id'] ?? 0),
            'subjectLabel' => isset($row['parent'])
                ? NetworkVlans::interfaceName($row['parent'], (int)$row['vid'])
                : '',
            'permission' => 'network.vlan',
            'outcome' => $outcome,
            'affectedCount' => 1,
            'text' => mb_substr($text, 0, Audit::MAX_DETAIL),
            'renderable' => 1
        ];
    }
}
