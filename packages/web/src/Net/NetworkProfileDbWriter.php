<?php
/**
 * The writes of a network profile import, through the Network pages' own
 * managers and audit rows (#2313 phase 7).
 *
 * Each method does what the page does after its validator passed: the same
 * manager call and the same Audit::record() type, subject and permission. An
 * imported scope, reservation, VLAN request, settings request or menu limit
 * cannot differ from one saved on its page. Nothing here deletes, and nothing
 * runs as root: the daemon applies the stored rows and requests, and its
 * guardedWrite() backup and rollback cover each apply.
 *
 * PHP version 7.4+
 *
 * @category NetworkProfileDbWriter
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Net;

use FOG\Audit\Audit;
use FOG\Items\PxeMenuPassword;
use FOG\Managers\NetworkLeaseManager;
use FOG\Managers\NetworkReservationManager;
use FOG\Managers\NetworkScopeManager;
use FOG\Managers\NetworkSettingsRequestManager;
use FOG\Managers\NetworkVlanManager;

/**
 * The writes of a network profile import.
 *
 * @category NetworkProfileDbWriter
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NetworkProfileDbWriter implements NetworkProfileWriter
{
    /**
     * The acting user's id.
     *
     * @var int
     */
    private $_userId;
    /**
     * Keeps the acting user.
     *
     * @param int $userId the acting user's id
     */
    public function __construct(int $userId)
    {
        $this->_userId = $userId;
    }
    /**
     * Records the audit row of a scope or a reservation, as its page does.
     *
     * @param string $type    the event type
     * @param int    $subject the row id
     * @param string $label   dhcp scope or dhcp reservation
     * @param string $text    the detail
     *
     * @return void
     */
    private function _audit(string $type, int $subject, string $label, string $text): void
    {
        Audit::record(
            [
                'type' => $type,
                'subjectType' => 'setting',
                'subjectID' => $subject,
                'subjectLabel' => $label,
                'permission' => 'settings.edit',
                'text' => substr($text, 0, Audit::MAX_DETAIL),
                'renderable' => 1
            ]
        );
    }
    /**
     * Stores a network settings request, as netsettingsPost() does.
     *
     * @param array $values NetworkSettings::validate() values
     *
     * @return int the request id
     */
    public function submitSettings(array $values): int
    {
        $id = (new NetworkSettingsRequestManager())->submit(
            $values,
            $this->_userId
        );
        Audit::record(
            [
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
            ]
        );
        return $id;
    }
    /**
     * Stores a VLAN add request, as netvlansPost() does. The row is pending;
     * the daemon applies it and the administrator confirms it.
     *
     * @param array $values NetworkVlans::validate() values
     *
     * @return int the row id
     */
    public function addVlan(array $values): int
    {
        $id = (new NetworkVlanManager())->add($values, $this->_userId);
        Audit::record(
            [
                'type' => Audit::VLAN_REQUESTED,
                'subjectType' => 'networkVlan',
                'subjectID' => $id,
                'subjectLabel' => NetworkVlans::interfaceName(
                    $values['parent'],
                    (int)$values['vid']
                ),
                'permission' => 'network.vlan',
                'outcome' => Audit::ALLOWED,
                'affectedCount' => 1,
                'text' => substr(
                    'add ' . NetworkVlans::interfaceName(
                        $values['parent'],
                        (int)$values['vid']
                    ) . ' ' . $values['address'],
                    0,
                    Audit::MAX_DETAIL
                ),
                'renderable' => 1
            ]
        );
        return $id;
    }
    /**
     * Stores a scope, as netscopesPost() does.
     *
     * @param array $values  the validated row and regProfileID
     * @param bool  $enabled whether the scope is on
     *
     * @return int the row id
     */
    public function addScope(array $values, bool $enabled): int
    {
        $manager = new NetworkScopeManager();
        $id = $manager->add($values, $this->_userId);
        $what = $values['name'] . ' ' . $values['network'] . '/'
            . $values['prefix'];
        $this->_audit('netscope.added', $id, 'dhcp scope', $what);
        if (!$enabled) {
            $manager->setEnabled($id, false);
            $this->_audit('netscope.disabled', $id, 'dhcp scope', $what);
        }
        return $id;
    }
    /**
     * Changes a scope, as netscopesPost() does.
     *
     * @param int   $id             the row id
     * @param array $values         the validated row and regProfileID
     * @param bool  $enabled        whether the scope is on
     * @param bool  $enabledChanged whether $enabled differs from the row
     *
     * @return void
     */
    public function editScope(
        int $id,
        array $values,
        bool $enabled,
        bool $enabledChanged
    ): void {
        $manager = new NetworkScopeManager();
        $manager->edit($id, $values);
        $what = $values['name'] . ' ' . $values['network'] . '/'
            . $values['prefix'];
        $this->_audit('netscope.changed', $id, 'dhcp scope', $what);
        if ($enabledChanged) {
            $manager->setEnabled($id, $enabled);
            $this->_audit(
                $enabled ? 'netscope.enabled' : 'netscope.disabled',
                $id,
                'dhcp scope',
                $what
            );
        }
    }
    /**
     * The FOG host an IPv4 reservation's MAC belongs to, as the page links it.
     *
     * @param array $values the validated row
     *
     * @return int the host id, 0 for none
     */
    private function _hostID(array $values): int
    {
        if ('v4' !== $values['family']) {
            return 0;
        }
        $hosts = (new NetworkLeaseManager())->hostsByMAC([$values['client']]);
        return (int)($hosts[$values['client']]['id'] ?? 0);
    }
    /**
     * Stores a reservation, as netreservationsPost() does.
     *
     * @param array $values  the validated row
     * @param bool  $enabled whether the reservation is on
     *
     * @return int the row id
     */
    public function addReservation(array $values, bool $enabled): int
    {
        $manager = new NetworkReservationManager();
        $id = $manager->add($values, $this->_hostID($values), $this->_userId);
        $what = $values['family'] . ' ' . $values['client'] . ' '
            . $values['address'];
        $this->_audit('netreservation.added', $id, 'dhcp reservation', $what);
        if (!$enabled) {
            $manager->setEnabled($id, false);
            $this->_audit('netreservation.disabled', $id, 'dhcp reservation', $what);
        }
        return $id;
    }
    /**
     * Changes a reservation, as netreservationsPost() does.
     *
     * @param int   $id             the row id
     * @param array $values         the validated row
     * @param bool  $enabled        whether the reservation is on
     * @param bool  $enabledChanged whether $enabled differs from the row
     *
     * @return void
     */
    public function editReservation(
        int $id,
        array $values,
        bool $enabled,
        bool $enabledChanged
    ): void {
        $manager = new NetworkReservationManager();
        $manager->edit($id, $values, $this->_hostID($values));
        $what = $values['family'] . ' ' . $values['client'] . ' '
            . $values['address'];
        $this->_audit('netreservation.changed', $id, 'dhcp reservation', $what);
        if ($enabledChanged) {
            $manager->setEnabled($id, $enabled);
            $this->_audit(
                $enabled ? 'netreservation.enabled' : 'netreservation.disabled',
                $id,
                'dhcp reservation',
                $what
            );
        }
    }
    /**
     * Limits a menu entry to one more scope, as the iPXE menu form does. The
     * scopes it is already limited to stay.
     *
     * @param int    $menuID    the menu entry id
     * @param string $scopeName the scope's name
     *
     * @throws \Exception when no scope has the name
     *
     * @return void
     */
    public function addMenuLimit(int $menuID, string $scopeName): void
    {
        $manager = new NetworkScopeManager();
        $scopeID = 0;
        foreach ($manager->all() as $row) {
            if (0 === strcasecmp($row['name'], $scopeName)) {
                $scopeID = (int)$row['id'];
                break;
            }
        }
        if ($scopeID < 1) {
            throw new \Exception('The scope does not exist.');
        }
        $ids = $manager->menuScopeIDs($menuID);
        if (in_array($scopeID, $ids, true)) {
            return;
        }
        $ids[] = $scopeID;
        sort($ids);
        $manager->setMenuScopes($menuID, $ids);
        PxeMenuPassword::audit(
            Audit::IPXEMENU_NETWORKS_SET,
            $menuID,
            'limited to networks ' . implode(',', $ids),
            ['permission' => 'ipxe.edit']
        );
    }
}
