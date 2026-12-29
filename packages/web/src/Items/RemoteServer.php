<?php
/**
 * One independent FOG server this server pulls images from.
 *
 * PHP version 7.4+
 *
 * @category RemoteServer
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * One independent FOG server this server pulls images from.
 *
 * ADR 0055, slice 3b. url is the source web root. pin is the TLS pin of its
 * certificate, and pendingPin holds a changed pin until an admin accepts it.
 * tokenCipher is the API token sealed by FOG\Util\RemoteSecret under the
 * remote.key file: the token is never stored in the clear and the key is never
 * in the database. storageGroupID names the group the pulled images land in;
 * NULL means the pass skips the server. pullAll makes the pass add each image
 * that the source offers (#3089), as the user in pullAllUser; 0 is nobody.
 * pullAllError says why that user may add no image now, or is empty.
 *
 * @category RemoteServer
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class RemoteServer extends FOGController
{
    /**
     * The state of a server whose pin is not confirmed yet.
     *
     * @var string
     */
    const STATE_PIN_NEW = 'pin_new';
    /**
     * The state of a server whose key changed after its pin was confirmed.
     *
     * @var string
     */
    const STATE_PIN_CHANGED = 'pin_changed';
    /**
     * The state of a server with a confirmed pin and no saved token.
     *
     * @var string
     */
    const STATE_NEEDS_TOKEN = 'needs_token';
    /**
     * The state of a server with a confirmed pin and a saved token.
     *
     * @var string
     */
    const STATE_READY = 'ready';

    /**
     * The table.
     *
     * @var string
     */
    protected $databaseTable = 'remoteServers';

    /**
     * Friendly names to column names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'rsID',
        'name' => 'rsName',
        'url' => 'rsURL',
        'pin' => 'rsPin',
        'pendingPin' => 'rsPendingPin',
        'tokenCipher' => 'rsTokenCipher',
        'storageGroupID' => 'rsStorageGroupID',
        'receiveBandwidth' => 'rsReceiveBandwidth',
        'pullAll' => 'rsPullAll',
        'pullAllUser' => 'rsPullAllUser',
        'pullAllError' => 'rsPullAllError',
        'enabled' => 'rsEnabled',
        'peerApprovalPull' => 'rsPeerApprovalPull',
        'peerApprovalTokenID' => 'rsPeerApprovalTokenID',
        'lastContact' => 'rsLastContact',
        'unreachableSince' => 'rsUnreachableSince',
        'lastError' => 'rsLastError',
        'createdTime' => 'rsCreated'
    ];

    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'name',
        'url'
    ];
}
