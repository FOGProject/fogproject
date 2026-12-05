<?php
/**
 * The error a deploy throws when the image deploy policy refuses it.
 *
 * PHP version 7.4+
 *
 * @category DeployRefused
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Exception;

/**
 * The error a deploy throws under the policy Require Verified (#2429).
 *
 * FOG\Util\DeployPolicy throws it when the image has no verified copy on the
 * node a deploy would use. A separate class lets a boot menu show the reason
 * to the person at the machine, where it would otherwise show a generic
 * failure. A caller that does not know the class sees an ordinary Exception
 * with the same message.
 *
 * @category DeployRefused
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class DeployRefused extends \Exception
{
}
