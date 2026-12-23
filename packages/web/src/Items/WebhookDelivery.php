<?php
/**
 * One event queued for one webhook endpoint.
 *
 * PHP version 7.4+
 *
 * @category WebhookDelivery
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * One event queued for one webhook endpoint.
 *
 * ADR 0051 section 6. State is pending, delivered or dead. UNIQUE
 * (event, endpoint) keeps one delivery per pair.
 *
 * @category WebhookDelivery
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class WebhookDelivery extends FOGController
{
    /**
     * The states WebhookSender and Endpoints write.
     */
    const STATES = ['pending', 'delivered', 'dead'];
    /**
     * The table.
     *
     * @var string
     */
    protected $databaseTable = 'webhookDeliveries';

    /**
     * Friendly names to column names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'wdlID',
        'eventID' => 'wdlEventID',
        'endpointID' => 'wdlEndpointID',
        'state' => 'wdlState',
        'attempts' => 'wdlAttempts',
        'nextAttempt' => 'wdlNextAttempt',
        'createdTime' => 'wdlCreatedTime'
    ];

    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'eventID',
        'endpointID'
    ];
}
