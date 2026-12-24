<?php
/**
 * Counts the API requests and how long they take.
 *
 * PHP version 7.4+
 *
 * @category Metrics
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

/**
 * Counts the API requests and how long they take.
 *
 * ADR 0067 D10. A PHP request shares no memory with the next one, so this
 * needs APCu. Without it there is no work after one check.
 *
 * A key is the prefix, the slot, the method, the status class and the route
 * name. A slot is one histogram bucket, or the sum. Nothing in a key comes
 * from the request: an unknown method, status or path has a fixed word.
 *
 * The number of keys has a limit. There are 13 slots (12 buckets and the sum),
 * 8 methods and 6 status classes: 13 * 8 * 6 = 624 keys for each route name,
 * those of plugins too, and 624 for 'none'. A real server has far fewer: a
 * route has one or two methods and a few statuses.
 *
 * @category Metrics
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class HttpMetrics
{
    /**
     * The upper bounds of the buckets, in seconds. One more bucket holds
     * what is slower than the last.
     *
     * @var array
     */
    const BOUNDS = [0.005, 0.01, 0.025, 0.05, 0.1, 0.25, 0.5, 1.0, 2.5, 5.0, 10.0];
    /**
     * The methods with a label of their own. Any other is 'other'.
     *
     * @var array
     */
    const METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS'];
    /**
     * The store. Only a test sets it. Null is APCu, when it is on.
     *
     * @var ApcuCounterStore|null
     */
    public static $store = null;
    /**
     * Are the requests counted?
     *
     * @return bool
     */
    public static function available()
    {
        return null !== self::$store || (function_exists('apcu_enabled') && apcu_enabled());
    }
    /**
     * Counts this request when it ends. Called once, at the start of each API
     * request.
     *
     * A shutdown function, because a request ends in many places: most
     * answers exit in HTTPResponseCodes::breakHead().
     *
     * @return void
     */
    public static function start()
    {
        if (!self::available()) {
            return;
        }
        register_shutdown_function(static function () {
            // The answer is not sent yet. An error here must not change it,
            // and a log line would repeat on every request.
            try {
                $route = is_array(Route::$matches) ? (Route::$matches['name'] ?? null) : null;
                self::record(
                    // A v2 route has the name of the v1 route it replaces.
                    null !== $route && ApiVersion::isV2() ? 'v2.' . $route : $route,
                    $_SERVER['REQUEST_METHOD'] ?? 'GET',
                    http_response_code(),
                    microtime(true) - (float)($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true))
                );
            } catch (\Throwable $e) {
                unset($e);
            }
        });
    }
    /**
     * Counts one request.
     *
     * @param string|null $route   The name in the route table, or null when
     *                             the request ended before a route matched.
     * @param string      $method  The method, as the client sent it.
     * @param int|bool    $status  The status. PHP gives false for one that
     *                             nothing set, which is a 200.
     * @param float       $seconds How long it took.
     *
     * @return void
     */
    public static function record($route, $method, $status, $seconds)
    {
        $store = self::_store();
        $class = (int)floor((is_int($status) ? $status : 200) / 100);
        $labels = implode(
            '|',
            [
                in_array($method, self::METHODS, true) ? $method : 'other',
                $class >= 1 && $class <= 5 ? $class . 'xx' : 'other',
                null === $route || '' === $route ? 'none' : $route
            ]
        );
        // The clock can be put back during a request.
        $seconds = max(0.0, $seconds);
        $slot = 0;
        while ($slot < count(self::BOUNDS) && $seconds > self::BOUNDS[$slot]) {
            $slot++;
        }
        // A whole number, because only that has an atomic add.
        $store->add(self::_prefix() . 'sum|' . $labels, (int)round($seconds * 1e6));
        $store->add(self::_prefix() . 'b' . $slot . '|' . $labels, 1);
    }
    /**
     * The samples of the two request families.
     *
     * The count is the total of the buckets and has no counter of its own, so
     * the two families and the +Inf bucket always agree.
     *
     * @return array Family name => list of [labels, value].
     */
    public static function samples()
    {
        $prefix = self::_prefix();
        $series = [];
        foreach (self::_store()->all($prefix) as $key => $value) {
            $parts = explode('|', substr($key, strlen($prefix)), 4);
            if (4 === count($parts)) {
                list($slot, $method, $class, $route) = $parts;
                $series[$route . '|' . $method . '|' . $class][$slot] = (int)$value;
            }
        }
        ksort($series);
        $samples = ['fog_http_requests_total' => [], 'fog_http_request_duration_seconds' => []];
        foreach ($series as $name => $slots) {
            $labels = array_combine(['route', 'method', 'status_class'], explode('|', $name));
            $count = 0;
            $buckets = [];
            foreach (self::BOUNDS as $slot => $bound) {
                $count += $slots['b' . $slot] ?? 0;
                $buckets[] = [$bound, $count];
            }
            $count += $slots['b' . count(self::BOUNDS)] ?? 0;
            $samples['fog_http_requests_total'][] = [$labels, $count];
            $samples['fog_http_request_duration_seconds'][] = [
                $labels,
                ['buckets' => $buckets, 'sum' => ($slots['sum'] ?? 0) / 1e6, 'count' => $count]
            ];
        }

        return $samples;
    }
    /**
     * The store.
     *
     * @return ApcuCounterStore
     */
    private static function _store()
    {
        return self::$store ?? new ApcuCounterStore();
    }
    /**
     * The start of every key. Each web root has its own, because two FOG
     * installs behind one PHP share the memory.
     *
     * @return string
     */
    private static function _prefix()
    {
        return 'fog.http.' . md5(BASEPATH) . '|';
    }
}
