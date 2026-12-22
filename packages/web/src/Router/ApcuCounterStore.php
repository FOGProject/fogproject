<?php
/**
 * Counters in APCu, which the PHP processes of one web server share.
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
 * Counters in APCu, which the PHP processes of one web server share.
 *
 * Other software on the server can use APCu too, so this reads only the keys
 * of its prefix and never clears the cache.
 *
 * @category Metrics
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class ApcuCounterStore implements CounterStore
{
    /**
     * Adds to a counter in one atomic step.
     *
     * @param string $key The counter.
     * @param int    $by  What to add.
     *
     * @return void
     */
    public function add($key, $by)
    {
        // '@': a full cache gives a warning, and a warning can reach the body.
        @apcu_inc($key, $by);
    }
    /**
     * Every counter whose key starts with a prefix.
     *
     * @param string $prefix The prefix.
     *
     * @return array Key => value.
     */
    public function all($prefix)
    {
        $counters = [];
        $entries = new \APCUIterator(
            '/^' . preg_quote($prefix, '/') . '/',
            APC_ITER_KEY | APC_ITER_VALUE
        );
        foreach ($entries as $entry) {
            $counters[$entry['key']] = $entry['value'];
        }

        return $counters;
    }
}
