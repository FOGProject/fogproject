<?php
/**
 * Sub menu hook changer.
 *
 * PHP version 7.4+
 *
 * @category SubMenuData
 * @package  FOGProject
 * @author   Peter Gilchrist <nah@nah.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Hooks;

use FOG\Base\Hook;

/**
 * Sub menu hook changer.
 *
 * @category SubMenuData
 * @package  FOGProject
 * @author   Peter Gilchrist <nah@nah.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class SubMenuData extends Hook
{
    /**
     * The name of this hook.
     *
     * @var string
     */
    public $name = 'SubMenuData';
    /**
     * The description of this hook.
     *
     * @var string
     */
    public $description = 'Change all SubMenu data for the new gui';
    /**
     * Is this hook active or not.
     *
     * @var bool
     */
    public $active = false;
    /**
     * The node to interact with.
     *
     * @var string
     */
    public $node = '';
    /**
     * Initializes object.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
        self::$HookManager->register(
            'SUB_MENULINK_DATA',
            [$this, 'subMenu']
        );
    }
    /**
     * The changer method.
     *
     * @param mixed $arguments The items to change.
     *
     * @return void
     */
    public function subMenu($arguments)
    {
        if (!isset($arguments['node']) || !$arguments['node']) {
            return;
        }
        switch (strtolower($arguments['node'])) {
            case 'home':
            case 'client':
            case 'report':
            case 'schema':
            case 'service':
            case 'module':
            case 'hwinfo':
            case 'license':
            case 'apitokens':
            case 'webhooks':
            case 'secureboot':
            case 'bootpins':
                $arguments['menu'] = [];
                break;
                // Moved out of the 'about' list below. Kept in step with the
                // 'kernels' case in FOGPage, which is the copy that runs.
            case 'kernels':
                $arguments['menu'] = [
                    'kernel' => _('Kernel Update'),
                    'initrd' => _('Initrd Update')
                ];
                break;
            case 'about':
                $arguments['menu'] = [
                    'home' => _('Versions & Updates'),
                    'certificates' => _('Certificates'),
                    'customizepxe' => _('iPXE Menu Item Settings'),
                    'newMenu' => _('iPXE New Menu Entry'),
                    'maclist' => _('MAC Address List'),
                    'settings' => _('FOG Settings'),
                    'config' => _('Database Backup & Restore')
                ];
                break;
                // Moved out of the 'about' list above. Kept in step with the
                // 'network' case in FOGPage, which is the copy that runs.
            case 'network':
                $arguments['menu'] = [
                    'netoverview' => _('Overview'),
                    'netservices' => _('Services'),
                    'netleases' => _('DHCP Leases'),
                    'netreservations' => _('Reservations'),
                    'netscopes' => _('DHCP Scopes'),
                    'nettopology' => _('Network Topology'),
                    'netrelay' => _('Routing and Relay'),
                    'netpxe' => _('PXE Health'),
                    'netvlans' => _('VLANs'),
                    'netdns' => _('DNS Names'),
                    'netdnsrecords' => _('DNS Records'),
                    'netsettings' => _('Settings'),
                    'netprofiles' => _('Profiles')
                ];
                break;
            case 'plugin':
                $arguments['menu'] = [
                    'home' => _('Home'),
                    'activate' => _('Activate Plugins'),
                    'install' => _('Install Plugins'),
                    'installed' => _('Installed Plugins')
                ];
                break;
            case 'task':
                $arguments['menu'] = [
                    'active' => _('Active Tasks'),
                    'activemulticast' => _('Active Multicast Tasks'),
                    'activesnapins' => _('Active Snapin Tasks'),
                    'activescheduled' => _('Scheduled Tasks'),
                ];
                if (\FOG\TaskHandling\WaitingRoom::enabled()) {
                    $arguments['menu']['waitingroom'] = _('Waiting Room');
                }
                break;
            case 'image':
            case 'storagenode':
            case 'storagegroup':
            case 'group':
            case 'host':
            case 'printer':
            case 'snapin':
            case 'user':
            default:
                break;
        }
    }
}
