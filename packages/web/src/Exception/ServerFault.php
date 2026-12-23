<?php
/**
 * A failure the server caused, not the request.
 *
 * PHP version 7.4+
 *
 * @category ServerFault
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Exception;

/**
 * A failure inside a page post that the server caused (a database error).
 *
 * FOGPagePost::handleEditPost() answers it with 500 where any other
 * exception is a 400. A post that cannot set its $serverFault flag, because
 * the failure surfaces below the page's build closure, throws this instead.
 *
 * @category ServerFault
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ServerFault extends \Exception
{
    /**
     * Runs a database write; a failure inside it is the server's fault.
     *
     * The message stays the failure's own, for the callers that log it. The
     * failure is kept as the previous exception, which tells a page that
     * the text is the driver's and not a phrase to show.
     *
     * @param callable $write The write.
     *
     * @throws self When the write throws.
     *
     * @return mixed What the write returned.
     */
    public static function wrap(callable $write)
    {
        try {
            return $write();
        } catch (\Exception $e) {
            throw new self($e->getMessage(), 0, $e);
        }
    }
}
