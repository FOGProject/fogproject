<?php
/**
 * The 403 a handler throws when a token's scope list refused it.
 *
 * PHP version 7.4+
 *
 * @category ScopeMissException
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Auth;

/**
 * The 403 that Authorization::assertPermission() and assertTaskType() throw.
 *
 * Scorecard row 75. It extends the exact class thrown before (\Exception), so
 * every existing catch still matches. It carries the scope the token's list
 * lacked, so RouteResponse::_sendCaught() names it in WWW-Authenticate from the
 * exception it caught, never from state left by an earlier refusal.
 *
 * @category ScopeMissException
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class ScopeMissException extends \Exception
{
    /**
     * The permission the token's scope list lacks.
     *
     * @var string
     */
    private $_scope;
    /**
     * Builds the exception.
     *
     * @param string $message the message
     * @param int    $code    the status
     * @param string $scope   the permission the scope list lacks
     */
    public function __construct($message, $code, $scope)
    {
        parent::__construct($message, $code);
        $this->_scope = (string)$scope;
    }
    /**
     * The permission the token's scope list lacks.
     *
     * @return string
     */
    public function getScope()
    {
        return $this->_scope;
    }
}
