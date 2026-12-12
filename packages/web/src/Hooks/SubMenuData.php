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
            case 'hwinfo':
                $arguments['menu'] = [];
                break;
            case 'about':
                $arguments['menu'] = [
                    'home' => _('Home'),
                    'license' => _('License'),
                    'kernel' => _('Kernel Update'),
                    'initrd' => _('Initrd Update'),
                    // Sits beside the two things it acts on: Secure Boot
                    // signing is a property of the kernel this server serves.
                    'secureBoot' => _('Secure Boot'),
                    'certificates' => _('Certificates'),
                    'pxemenu' => _('iPXE Menu Configuration'),
                    'customizepxe' => _('iPXE Menu Item Settings'),
                    'newMenu' => _('iPXE New Menu Entry'),
                    'maclist' => _('MAC Address List'),
                    // Beside FOG Settings, which is where the server-wide
                    // fog-api-token lives -- so both halves of API
                    // credentials are found in one place.
                    'apitokens' => _('API Tokens'),
                    // Outbound webhooks (ADR 0051). In FOGPage too, which is
                    // the copy that runs.
                    'webhooks' => _('Webhooks'),
                    'bootpins' => _('Boot PINs'),
                    // Deleted iPXE menu items, which can be restored (#2445).
                    // In FOGPage too, which is the copy that runs.
                    'recentlydeleted' => _('Recently Deleted'),
                    'settings' => _('FOG Settings'),
                    'config' => _('Configuration Save')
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
