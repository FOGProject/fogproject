<?php
/**
 * One firmware release that FOS reports as offered for a host (#2457).
 *
 * PHP version 7.4+
 *
 * @category Firmware
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * One firmware release that FOS reports as offered for a host.
 *
 * The Firmware Update task posts the is-upgrade releases of each device
 * before it installs anything. The rows feed the Firmware page, so an
 * administrator has something to approve. The server never decodes the LVFS
 * metadata. No core API route reaches this class: it is not in
 * Route::$validClasses.
 *
 * @category Firmware
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class FirmwareOffer extends FOGController
{
    /**
     * The firmwareOffer table.
     *
     * @var string
     */
    protected $databaseTable = 'firmwareOffer';
    /**
     * The firmwareOffer fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'foID',
        'hostID' => 'foHostID',
        'deviceID' => 'foDeviceID',
        'guids' => 'foGuids',
        'name' => 'foName',
        'vendor' => 'foVendor',
        'plugin' => 'foPlugin',
        'version' => 'foVersion',
        'cab' => 'foCab',
        'sha256' => 'foSha256',
        'date' => 'foDate'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'hostID',
        'deviceID'
    ];
    /**
     * Ends in "id" but is not one: foDeviceID is the fwupd DeviceId.
     *
     * @var array
     */
    protected $databaseFieldsNotInt = [
        'deviceID'
    ];
}
