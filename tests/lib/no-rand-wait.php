<?php
/**
 * Skips the pause in FOGBase::randWait() for a test.
 *
 * TaskQueue::checkout() waits up to two seconds, at random, so clients that
 * finish together do not all write at once. A test that runs many checkouts,
 * one after the other, waits for nothing. randWait() calls usleep()
 * unqualified, so PHP finds this function first. Include this file before the
 * first checkout: PHP remembers which function a call found.
 */

namespace FOG\Base;

/**
 * Stands in for usleep() in FOG\Base.
 *
 * @param int $microseconds The pause that is skipped.
 *
 * @return void
 */
function usleep($microseconds)
{
}
