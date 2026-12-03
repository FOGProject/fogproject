<?php
/**
 * The error a group multicast deploy throws when its hosts span storage groups.
 *
 * PHP version 7.4+
 *
 * @category MulticastSplitRequired
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Exception;

/**
 * The error a group multicast deploy throws when its hosts span storage groups
 * and the caller has not confirmed a split (#2313).
 *
 * One multicast session has one sender, and the sender runs on one storage
 * group's master node. Hosts that resolve to different groups cannot share a
 * session, so the deploy needs one session for each. It creates nothing until
 * the caller confirms. A separate class lets the page answer HTTP 409 with the
 * list of groups, and the REST route answer HTTP 400 with the same list in the
 * message.
 *
 * @category MulticastSplitRequired
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class MulticastSplitRequired extends \Exception
{
    /**
     * The storage groups the hosts fall into.
     *
     * @var array<int, array{groupID: int, name: string, hostCount: int}>
     */
    private $_buckets;

    /**
     * Whether a schedule, not an instant deploy, raised the error.
     *
     * @var bool
     */
    private $_scheduled;

    /**
     * Builds the error.
     *
     * @param string $message   The text for a caller with no list to show.
     * @param array  $buckets   One entry per storage group: groupID, name and
     *                          hostCount.
     * @param int    $code      The exception code.
     * @param bool   $scheduled True when a schedule raised it. A schedule
     *                          cannot be split, so the caller offers no
     *                          confirmation.
     */
    public function __construct(
        string $message,
        array $buckets,
        int $code = 0,
        bool $scheduled = false
    ) {
        parent::__construct($message, $code);
        $this->_buckets = $buckets;
        $this->_scheduled = $scheduled;
    }

    /**
     * Whether a schedule raised the error, so a split cannot resolve it.
     *
     * @return bool
     */
    public function isScheduled(): bool
    {
        return $this->_scheduled;
    }

    /**
     * The storage groups the hosts fall into.
     *
     * @return array<int, array{groupID: int, name: string, hostCount: int}>
     */
    public function getBuckets(): array
    {
        return $this->_buckets;
    }
}
