<?php
/**
 * One request to change the DHCP, DNS and router advertisement settings.
 *
 * PHP version 7.4+
 *
 * @category NetworkSettingsRequest
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * One request to change the DHCP, DNS and router advertisement settings.
 *
 * The Network Settings page validates the values and stores them here as a
 * pending request. FOGNetworkServices, the root daemon on the master node,
 * validates the payload again and applies it. So the web user never writes a
 * DHCP file. NetworkSettingsRequestManager::submit() is the one writer on the
 * web side: it supersedes the pending requests and inserts the new one in a
 * single transaction, which a single save() through this class cannot do.
 *
 * DELIBERATELY ABSENT FROM Route::$validClasses, as NetworkLease and BootPin
 * are. A generic CRUD surface would let an API caller store a payload the
 * page never validated, and the daemon would apply it as root.
 *
 * @category NetworkSettingsRequest
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NetworkSettingsRequest extends FOGController
{
    /**
     * The table.
     *
     * @var string
     */
    protected $databaseTable = 'networkSettingsRequests';
    /**
     * Friendly names to column names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'nsrID',
        'payload' => 'nsrPayload',
        'requestedBy' => 'nsrRequestedBy',
        'requestedAt' => 'nsrRequestedAt',
        'state' => 'nsrState',
        'message' => 'nsrMessage',
        'doneAt' => 'nsrDoneAt'
    ];
    /**
     * The required fields. They keep the date test
     * (tests/date-columns-nullable.test.php) satisfied, since nsrRequestedAt
     * is a NOT NULL date; they are not a save path.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'payload',
        'requestedAt',
        'state'
    ];
}
