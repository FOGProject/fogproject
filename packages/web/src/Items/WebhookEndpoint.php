<?php
/**
 * One webhook endpoint belonging to one user.
 *
 * PHP version 7.4+
 *
 * @category WebhookEndpoint
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * One webhook endpoint belonging to one user.
 *
 * ADR 0051 section 6. The signing secret is stored twice: secretHash
 * (sha256 hex) answers the shown-once check, secretEnc (aes-256-cbc
 * under the key file read by FOG\Webhook\SecretBox) is what the sender
 * signs with. The key is never in the database.
 *
 * @category WebhookEndpoint
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class WebhookEndpoint extends FOGController
{
    /**
     * The table.
     *
     * @var string
     */
    protected $databaseTable = 'webhookEndpoints';

    /**
     * Friendly names to column names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'wepID',
        'ownerID' => 'wepOwnerID',
        'name' => 'wepName',
        'url' => 'wepURL',
        'events' => 'wepEvents',
        'enabled' => 'wepEnabled',
        'paused' => 'wepPaused',
        'deadCount' => 'wepDeadCount',
        'secretHash' => 'wepSecretHash',
        'secretEnc' => 'wepSecretEnc',
        'prevSecretEnc' => 'wepPrevSecretEnc',
        'prevSecretExpires' => 'wepPrevSecretExpires',
        'createdTime' => 'wepCreatedTime',
        'createdBy' => 'wepCreatedBy'
    ];

    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'ownerID',
        'url',
        'events',
        'secretHash',
        'secretEnc'
    ];
}
