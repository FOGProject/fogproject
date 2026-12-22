<?php
/**
 * Which version of the REST API the request is on.
 *
 * PHP version 7.4+
 *
 * @category ApiVersion
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Router;

/**
 * Whether the request is on /api/v2 (ADR 0050).
 *
 * Problem::$strict means "v1" to the services that shape a v1 answer, so v2
 * does not set it. A service whose rule is for every versioned prefix asks
 * typed() instead.
 *
 * @category ApiVersion
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
final class ApiVersion
{
    /**
     * The path segment of v2, after the webroot.
     */
    const V2_SEGMENT = 'api/v2';
    /**
     * The stability of v2: `preview`, or `stable` once it is frozen.
     */
    const V2_STABILITY = 'preview';
    /**
     * Whether the request is on /api/v2.
     *
     * @var bool
     */
    private static $_v2 = false;
    /**
     * Records whether the request is on /api/v2.
     *
     * @param bool $v2 Whether it is.
     *
     * @return void
     */
    public static function setV2($v2)
    {
        self::$_v2 = (bool)$v2;
    }
    /**
     * Whether the request is on /api/v2.
     *
     * @return bool
     */
    public static function isV2()
    {
        return self::$_v2;
    }
    /**
     * Whether the request is on a versioned prefix: v1 or v2.
     *
     * @return bool
     */
    public static function typed()
    {
        return self::$_v2 || Problem::$strict;
    }
    /**
     * Whether a request path is on /api/v2.
     *
     * @param string $path        The path, with the webroot and no query.
     * @param string $webrootbase The webroot in '/x/' form.
     *
     * @return bool
     */
    public static function pathIsV2($path, $webrootbase)
    {
        $prefix = $webrootbase . self::V2_SEGMENT;

        return $path === $prefix || 0 === strpos((string)$path, $prefix . '/');
    }
}
