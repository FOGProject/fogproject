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
    /**
     * Whether an archived deploy was refused, and did not fail.
     *
     * A multicast has refusals that are not this class: a full server, no
     * free port, a choice the task type does not have. They are a plain
     * exception or carry a 400. A busy port lock (503), a coded server fault
     * and a database error are not refusals.
     *
     * Host::createImagePackage() gives the boot menu a plain exception for
     * every error, with the first one as its previous. The first one decides.
     *
     * @param \Throwable $error What the deploy threw.
     *
     * @return bool
     */
    public static function isRefusal(\Throwable $error): bool
    {
        if ($error instanceof self || 400 === $error->getCode()) {
            return true;
        }
        $first = $error->getPrevious();
        return self::isPlainRefusal($error)
            && (null === $first || self::isRefusal($first));
    }

    /**
     * Whether a model refused with a plain exception.
     *
     * Not a 5xx, and not a database error thrown again as a plain exception.
     *
     * @param \Throwable $error What the deploy threw.
     *
     * @return bool
     */
    public static function isPlainRefusal(\Throwable $error): bool
    {
        // class-name consumer: compared with a built-in class.
        return 'Exception' === get_class($error)
            && $error->getCode() < 500
            && false === strpos($error->getMessage(), 'SQLSTATE');
    }
}
