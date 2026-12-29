<?php
/**
 * The body of a webhook delivery, in the version the webhook asks for.
 *
 * PHP version 7.4+
 *
 * @category EventBody
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Webhook;

use FOG\Router\V2Entity;
use FOG\Router\V2Name;

/**
 * The body of a webhook delivery, in the version the webhook asks for.
 *
 * ADR 0051, amended 2026-12-22. webhookEvents.wevPayload holds the v1 body.
 * The v2 body is made from it when it is sent, so one event is one row
 * whatever its webhooks ask for.
 *
 * @category EventBody
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class EventBody
{
    /**
     * The version that has a body of its own. Any other gets the stored text.
     *
     * @var string
     */
    const VERSION = 'v2';

    /**
     * The keys `data` can hold, and the model property each one is. V2Name
     * makes the v2 name from the property.
     *
     * @var array
     */
    const KEYS = [
        'taskID' => 'taskID',
        'hostID' => 'hostID',
        'taskTypeID' => 'typeID',
        'stateID' => 'stateID',
        'imageID' => 'imageID',
        'snapinID' => 'snapinID',
        'restored' => 'restored',
        'fields' => 'fields',
        'endpoint' => 'webhookID'
    ];

    /**
     * The v2 name of a key of `data`.
     *
     * @param string $key The key in the stored payload.
     *
     * @return string|null Null for a key with no name.
     */
    public static function name($key)
    {
        return isset(self::KEYS[$key]) ? V2Name::field(self::KEYS[$key]) : null;
    }

    /**
     * The body to send.
     *
     * @param string $stored  The stored payload.
     * @param string $version The version the webhook asks for.
     *
     * @return string
     */
    public static function of($stored, $version)
    {
        $event = self::VERSION === $version ? json_decode($stored, true) : null;
        if (!isset($event['id'], $event['type'], $event['occurredAt'], $event['data'])
            || !is_array($event['data'])
        ) {
            return $stored;
        }
        $data = [];
        foreach ($event['data'] as $key => $value) {
            $name = self::name($key);
            if (null !== $name) {
                $data[$name] = 'fields' === $key ? self::_fields($event['type'], $value) : $value;
            }
        }

        return (string)json_encode(
            [
                'id' => $event['id'],
                'type' => $event['type'],
                'apiVersion' => self::VERSION,
                'occurredAt' => $event['occurredAt'],
                // An object, also when no key has a name.
                'data' => (object)$data
            ],
            JSON_UNESCAPED_SLASHES
        );
    }

    /**
     * The v2 names of the properties that changed, sorted. One that v2 does
     * not have is left out.
     *
     * @param string $wire       The wire name of the event.
     * @param mixed  $properties The property names of the model. Anything but a
     *                           list, or an event with no class, gives no names.
     *
     * @return array
     */
    private static function _fields($wire, $properties)
    {
        $class = EntityEvents::classOf($wire);
        if ('' === $class || !is_array($properties)) {
            return [];
        }
        $names = array_keys(
            array_filter(
                V2Entity::fields($class),
                static function (array $field) use ($properties) {
                    return in_array($field['key'], $properties, true);
                }
            )
        );
        sort($names);

        return $names;
    }
}
