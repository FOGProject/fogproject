<?php
/**
 * Where HttpMetrics keeps its counters.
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
 * Where HttpMetrics keeps its counters. ApcuCounterStore in production, an
 * array in a test that runs without the extension.
 *
 * @category Metrics
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
interface CounterStore
{
    /**
     * Adds to a counter in one atomic step. A missing counter starts at 0.
     *
     * @param string $key The counter.
     * @param int    $by  What to add.
     *
     * @return void
     */
    public function add($key, $by);
    /**
     * Every counter whose key starts with a prefix.
     *
     * @param string $prefix The prefix.
     *
     * @return array Key => value.
     */
    public function all($prefix);
}
