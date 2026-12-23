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
 * A deploy refusal due to policy or an ineligible archived selection.
 *
 * FOG\Util\DeployPolicy throws it when the image has no verified copy on the
 * node a deploy would use. Archived task admission also uses it for a
 * known validation failure. The type lets callers distinguish a refusal
 * from a failure while reading or writing server state.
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
