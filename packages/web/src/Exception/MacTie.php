<?php
/**
 * The MAC addresses of a computer fit several hosts equally well.
 *
 * PHP version 7.4+
 *
 * @category MacTie
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Exception;

/**
 * HostManager::getHostByMacAddresses() throws it when the MAC addresses of a
 * computer belong to several hosts that hold the same highest number of them.
 *
 * Its message is for an administrator and has the host IDs. A computer gets
 * the text of publicText(): FOGBase::getHostItem() calls hideHosts().
 *
 * @category MacTie
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class MacTie extends \Exception
{
    /**
     * Replaces the message with the text for the computer that asked.
     *
     * @return self
     */
    public function hideHosts(): self
    {
        $this->message = implode(' ', self::publicText());
        return $this;
    }

    /**
     * The text for the computer that asked. It is not signed in, so the text
     * names no host. Each sentence fits on one line of a boot screen.
     *
     * @return string[] one sentence each
     */
    public static function publicText(): array
    {
        return [
            _('FOG cannot tell which host this computer is.'),
            _('Its MAC addresses belong to more than one host.'),
            _('An administrator must correct the MAC addresses.'),
            _('The error log of the FOG server names the hosts.')
        ];
    }
}
