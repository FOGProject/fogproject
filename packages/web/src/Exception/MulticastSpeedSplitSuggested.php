<?php
/**
 * The error a group multicast deploy throws when some hosts are much slower.
 *
 * PHP version 7.4+
 *
 * @category MulticastSpeedSplitSuggested
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

declare(strict_types=1);

namespace FOG\Exception;

/**
 * The error a group multicast deploy throws when the caller asked for the
 * speed check and some hosts would hold the session back (#2391 phase 2).
 *
 * A multicast session moves at the speed of its slowest receiver.
 * HostImagingRate::suggestSplit() marks the hosts whose own session makes
 * the average host finish at least 20% sooner, by its prediction (#2469),
 * or whose disk is failing. The deploy creates nothing
 * and the page answers HTTP 409 with the hosts, so the admin can keep one
 * session or put the slow hosts in their own. Only an instant deploy from the
 * group page or the host list asks: the REST route and the scheduler never
 * pass 'ask', so they never see this.
 *
 * @category MulticastSpeedSplitSuggested
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class MulticastSpeedSplitSuggested extends \Exception
{
    /**
     * The storage group buckets that have a suggestion.
     *
     * @var array<int, array{groupID: int, group: string, hosts: array<int, array{id: int, name: string, median: float|null, failing: bool, slow: bool}>, predicted: array{one: int, average: int, last: int}|null}>
     */
    private $_buckets;

    /**
     * Builds the error.
     *
     * @param string $message The text for a caller with no list to show.
     * @param array  $buckets One entry per storage group with a suggestion:
     *                        groupID, group (its name), hosts, each with
     *                        id, name, median, failing and slow, and
     *                        predicted (one, average and last in seconds,
     *                        or null).
     * @param int    $code    The exception code.
     */
    public function __construct(
        string $message,
        array $buckets,
        int $code = 0
    ) {
        parent::__construct($message, $code);
        $this->_buckets = $buckets;
    }

    /**
     * The storage group buckets that have a suggestion.
     *
     * @return array<int, array{groupID: int, group: string, hosts: array<int, array{id: int, name: string, median: float|null, failing: bool, slow: bool}>, predicted: array{one: int, average: int, last: int}|null}>
     */
    public function getBuckets(): array
    {
        return $this->_buckets;
    }
}
