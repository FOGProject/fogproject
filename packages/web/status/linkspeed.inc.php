<?php
/**
 * The link speed of a network interface, from sysfs.
 *
 * bandwidth.php reports it as `speed`, and the multicast manager reads that
 * value as a node's bandwidth budget (FOGProject/fogproject#2471). A plain
 * function, so the test can call it without the autoloader or a web request.
 *
 * PHP version 7.4+
 *
 * @category Bandwidth
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

/**
 * The link speed of an interface, in Mbit/s.
 *
 * Reads <sysNet>/<basename($dev)>/speed. The kernel writes -1 for an unknown
 * speed, and a read of the file on a link that is down fails with EINVAL.
 *
 * @param string $dev    The interface name. Only its last part is used.
 * @param string $sysNet The sysfs net directory. A test passes a fake tree.
 *
 * @return int The speed when it is above 0. Else 0: no file, a failed read,
 *             0 or less.
 */
function fog_link_speed_mbps(string $dev, string $sysNet = '/sys/class/net'): int
{
    $file = rtrim($sysNet, '/') . '/' . basename($dev) . '/speed';
    if (!is_file($file) || !is_readable($file)) {
        return 0;
    }
    // @: the read of a down link's speed raises a warning (EINVAL).
    $raw = @file_get_contents($file);
    if (false === $raw) {
        return 0;
    }
    $speed = (int)trim($raw);
    return $speed > 0 ? $speed : 0;
}
