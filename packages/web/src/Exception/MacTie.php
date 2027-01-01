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
 * them ($additional). It also throws it when a failed read hides which of
 * several hosts has the most of them ($unread).
 *
 * A class of its own, so a caller can tell it from every other error.
 * HostManager::settleMacTie() takes it and asks the hardware identity.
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
     * Whether a read of the MACs failed, so another host may have more of
     * them. The hardware identity then does not decide either.
     *
     * @var bool
     */
    public $unread;
    /**
     * The MAC addresses that no host has, in the order of $macs. Set by
     * HostManager::settleMacTie(). A new computer can have none.
     *
     * @var string[]
     */
    public $free = [];
    /**
     * Whether register mode proves that the computer is new: no host matches
     * its hardware, and its serial contradicts every tied host. Set by
     * HostManager::settleMacTie().
     *
     * @var bool
     */
    public $proven = false;

    /**
     * @param string $message    the text for an administrator, with the host IDs
     * @param array  $hostIDs    the tied hosts
     * @param array  $macs       the MAC addresses that were looked up
     * @param bool   $additional whether no host matches by its primary MAC
     * @param bool   $unread     whether a read of the MACs failed
     */
    public function __construct(
        string $message,
        array $hostIDs,
        array $macs,
        bool $additional = false,
        bool $unread = false
    ) {
        parent::__construct($message);
        $this->hostIDs = array_values(array_map('intval', $hostIDs));
        $this->macs = array_values(array_map('strval', $macs));
        $this->additional = $additional;
        $this->unread = $unread;
    }

    /**
     * Whether no host has the first MAC address of the computer.
     *
     * @return bool
     */
    public function firstIsFree(): bool
    {
        return [] !== $this->free && strtolower($this->macs[0]) === $this->free[0];
    }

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
