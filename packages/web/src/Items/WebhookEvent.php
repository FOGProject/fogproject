<?php
/**
 * One task outcome that webhooks announce.
 *
 * PHP version 7.4+
 *
 * @category WebhookEvent
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Items;

use FOG\Base\FOGController;

/**
 * One task outcome that webhooks announce.
 *
 * ADR 0051 section 6. One row per (task, wire name), written by
 * FOG\Webhook\Outbox beside the task state change. The payload holds ids
 * only. FOGWebhookSender fans the row out to one webhookDeliveries row
 * per matching endpoint.
 *
 * @category WebhookEvent
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class WebhookEvent extends FOGController
{
    /**
     * The table.
     *
     * @var string
     */
    protected $databaseTable = 'webhookEvents';

    /**
     * Friendly names to column names.
     *
     * @var array
     */
    protected $databaseFields = [
        'id' => 'wevID',
        'uuid' => 'wevUuid',
        'taskID' => 'wevTaskID',
        'wireName' => 'wevWireName',
        'payload' => 'wevPayload',
        'occurredAt' => 'wevOccurredAt',
        'fannedOut' => 'wevFannedOut'
    ];

    /**
     * The required fields.
     *
     * @var array
     */
    protected $databaseFieldsRequired = [
        'uuid',
        'taskID',
        'wireName',
        'payload',
        // Always set by the writer: the retention date column, and a
        // NOT NULL datetime save() would otherwise write NULL into.
        'occurredAt'
    ];
}
