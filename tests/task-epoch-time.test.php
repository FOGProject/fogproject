<?php
/**
 * #2711: a 10-digit task time is an epoch (seconds since 1970), not a date
 * string. Before the fix a real epoch threw in Task::set() and
 * '1234567890' was stored as year 7890.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   FOG Project <info@fogproject.org>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Items\Task;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('task-epoch-time');
FogTestHarness::fakeDb();
error_reporting(E_ERROR | E_PARSE);
$t = new FogChecks();

$zone = Task::storageTimeZone();
foreach (['scheduledStartTime', 'checkInTime'] as $key) {
    foreach (['1796000000', '1234567890'] as $epoch) {
        $want = (new \DateTime('@' . $epoch))->setTimezone($zone)->format('Y-m-d H:i:s');
        try {
            $got = (string)(new Task())->set($key, $epoch)->get($key);
        } catch (\Throwable $e) {
            $got = 'threw: ' . $e->getMessage();
        }
        $t->check("$key $epoch is stored as $want (got $got)", $want === $got);
    }
    // A date string is left as it was.
    $got = (string)(new Task())->set($key, '2026-12-11 10:00:00')->get($key);
    $t->check("$key keeps a date string (got $got)", '2026-12-11 10:00:00' === $got);
}

$t->finish();
