<?php
/**
 * The error a MAC lookup throws when several hosts match equally well (#4506).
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
 * computer belong to several hosts and name none of them: the hosts hold the
 * same highest number of the addresses, or no host has its primary MAC among
 * them ($additional).
 *
 * A class of its own, so a caller can tell a tie from a failed read.
 * HostManager::settleMacTie() takes it and asks the hardware identity.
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
     * The IDs of the tied hosts.
     *
     * @var int[]
     */
    public $hostIDs;
    /**
     * The MAC addresses that were looked up.
     *
     * @var string[]
     */
    public $macs;
    /**
     * Whether the hosts match by an additional MAC only, none by its primary.
     *
     * @var bool
     */
    public $additional;

    /**
     * @param string $message    the text for an administrator, with the host IDs
     * @param array  $hostIDs    the tied hosts
     * @param array  $macs       the MAC addresses that were looked up
     * @param bool   $additional whether no host matches by its primary MAC
     */
    public function __construct(string $message, array $hostIDs, array $macs, bool $additional = false)
    {
        parent::__construct($message);
        $this->hostIDs = array_values(array_map('intval', $hostIDs));
        $this->macs = array_values(array_map('strval', $macs));
        $this->additional = $additional;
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
