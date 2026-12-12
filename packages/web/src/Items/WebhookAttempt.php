<?php
/**
 * One send attempt of one webhook delivery.
 *
 * PHP version 7.4+
 *
 * @category WebhookAttempt
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * One send attempt of one webhook delivery.
 *
 * ADR 0051 section 6. The response body is stored (first 1 KiB) on a
 * non-2xx answer only.
 *
 * @category WebhookAttempt
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class WebhookAttempt extends FOGController
{
    /**
     * The table.
     *
     * @var string
     */
    protected $databaseTable = 'webhookAttempts';

    /**
     * Friendly names to column names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'watID',
        'deliveryID' => 'watDeliveryID',
        'time' => 'watTime',
        'status' => 'watStatus',
        'durationMs' => 'watDurationMs',
        'response' => 'watResponse',
        'error' => 'watError'
    ];

    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'deliveryID',
        // Always set by the writer: the retention date column, and a
        // NOT NULL datetime save() would otherwise write NULL into.
        'time'
    ];
}
