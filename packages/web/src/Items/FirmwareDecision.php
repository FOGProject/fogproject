<?php
/**
 * One decision on one firmware release of one device GUID (#2457, phase 3).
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
 * One decision on one firmware release of one device GUID.
 *
 * An administrator approves or excludes a release on the Firmware page. The
 * unique key on (fdGuid, fdVersion) makes a new decision replace the old one.
 * The CAB name, the SHA-256 and the device text are copied from the offer row
 * the administrator acted on, so the decision stands on its own after the
 * offer row is gone. No core API route reaches this class: it is not in
 * Route::$validClasses.
 *
 * @category Firmware
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class FirmwareDecision extends FOGController
{
    /**
     * The two states of a decision.
     */
    const APPROVED = 'approved';
    const EXCLUDED = 'excluded';
    /**
     * The firmwareDecision table.
     *
     * @var string
     */
    protected $databaseTable = 'firmwareDecision';
    /**
     * The firmwareDecision fields and common names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'fdID',
        'guid' => 'fdGuid',
        'version' => 'fdVersion',
        'cab' => 'fdCab',
        'sha256' => 'fdSha256',
        'name' => 'fdName',
        'vendor' => 'fdVendor',
        'plugin' => 'fdPlugin',
        'state' => 'fdState',
        'user' => 'fdUser',
        'date' => 'fdDate'
    ];
    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'guid',
        'version',
        'state'
    ];
    /**
     * Ends in "id" but is not one: guid is a device GUID. Without this,
     * save() would read the name as a foreign key and refuse the row.
     *
     * @var array
     */
    protected $databaseFieldsNotInt = [
        'guid'
    ];
}
