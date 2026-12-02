<?php
/**
 * One request to add or remove a server name.
 *
 * PHP version 7.4+
 *
 * @category NetworkNameRequest
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * One request to add or remove a server name.
 *
 * The DNS Names page validates a name and stores it here as a pending
 * request (#2313). FOGNetworkServices, the root daemon on the master node,
 * validates the request again and applies it: it writes
 * NET_extra_server_names in .fognetwork and runs lib/common/apply-names.sh,
 * which issues the web leaf again. So the web user never writes a file.
 * NetworkNameRequestManager::submit() is the one writer on the web side: it
 * refuses a second open request and inserts the new one in a single
 * transaction, which a single save() through this class cannot do.
 *
 * DELIBERATELY ABSENT FROM Route::$validClasses, as NetworkSettingsRequest
 * is. A generic CRUD surface would let an API caller store a name the page
 * never validated, and the daemon would put it in a certificate as root.
 *
 * @category NetworkNameRequest
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class NetworkNameRequest extends FOGController
{
    /**
     * The table.
     *
     * @var string
     */
    protected $databaseTable = 'networkNameRequests';
    /**
     * Friendly names to column names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'nnrID',
        'action' => 'nnrAction',
        'name' => 'nnrName',
        'requestedBy' => 'nnrRequestedBy',
        'requestedAt' => 'nnrRequestedAt',
        'state' => 'nnrState',
        'message' => 'nnrMessage',
        'doneAt' => 'nnrDoneAt'
    ];
    /**
     * The required fields. They keep the date test
     * (tests/date-columns-nullable.test.php) satisfied, since nnrRequestedAt
     * is a NOT NULL date; they are not a save path.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'action',
        'name',
        'requestedAt',
        'state'
    ];
}
