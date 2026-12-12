<?php
/**
 * The webhook retry schedule.
 *
 * PHP version 7.4+
 *
 * @category RetrySchedule
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

namespace FOG\Webhook;

/**
 * The webhook retry schedule.
 *
 * ADR 0051 Decision 2. Attempt 1 is immediate. Each failure then waits 30
 * seconds, 2 minutes, 10 minutes, 1 hour and 6 hours, each with jitter of
 * up to 10 percent either way, so a burst of failures does not retry in
 * step. A failure of the 5th retry (the 6th attempt) makes the delivery
 * dead. An endpoint with 50 consecutive dead deliveries is paused.
 *
 * @category RetrySchedule
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */
class RetrySchedule
{
    /**
     * Seconds to wait before retry 1, 2, 3, 4 and 5.
     *
     * @var int[]
     */
    const DELAYS = [30, 120, 600, 3600, 21600];

    /**
     * Jitter, as a fraction of the delay, either way.
     *
     * @var float
     */
    const JITTER = 0.10;

    /**
     * Consecutive dead deliveries that pause an endpoint.
     *
     * @var int
     */
    const PAUSE_AT = 50;

    /**
     * Seconds to wait after a failed attempt.
     *
     * @param int           $attempts Attempts made so far, this one included.
     * @param callable|null $rand     A test replaces the random source with
     *                                callable(): float in [-1, 1].
     *
     * @return int|null Seconds, or null when no retry is left (dead).
     */
    public static function delayAfter($attempts, $rand = null)
    {
        $attempts = (int)$attempts;
        if ($attempts < 1 || $attempts > count(self::DELAYS)) {
            return null;
        }
        $base = self::DELAYS[$attempts - 1];
        $r = null === $rand ?
            mt_rand(-1000000, 1000000) / 1000000 :
            (float)call_user_func($rand);
        $r = max(-1.0, min(1.0, $r));
        return (int)round($base * (1 + self::JITTER * $r));
    }
}
