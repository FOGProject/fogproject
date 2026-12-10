<?php
/**
 * FOGPingHosts skips a host that has checked in since the last cycle, whichever
 * client it runs.
 *
 * The legacy FOG Client writes hostLastCheckin and the fog-agent writes
 * hostAgentCheckin. The skip loop read only lastcheckin, so an agent host was
 * pinged, its name did not resolve, and the ENXIO overwrote its status.
 *
 * This calls PingHosts::recentCheckins() directly, with rows shaped like
 * Route::getIds() answers them (friendly name => value).
 *
 * Usage: php tests/ping-skip-honors-agent-checkin.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('ping-skip-honors-agent-checkin');
$t = new FogChecks();

$cutoff = '2026-12-10 12:00:00';
$recent = '2026-12-10 12:03:00';
$old = '2026-12-10 11:00:00';
$rows = [
    ['id' => 1, 'lastcheckin' => $recent, 'agentCheckin' => null],
    ['id' => 2, 'lastcheckin' => null, 'agentCheckin' => $recent],
    ['id' => 3, 'lastcheckin' => $old, 'agentCheckin' => $recent],
    ['id' => 4, 'lastcheckin' => $recent, 'agentCheckin' => $old],
    ['id' => 5, 'lastcheckin' => $old, 'agentCheckin' => $old],
    ['id' => 6, 'lastcheckin' => null, 'agentCheckin' => null],
    ['id' => 7, 'lastcheckin' => '0000-00-00 00:00:00', 'agentCheckin' => '0000-00-00 00:00:00'],
    ['id' => 8, 'lastcheckin' => '', 'agentCheckin' => $recent],
];
$skip = \FOG\Service\PingHosts::recentCheckins($rows, $cutoff);

$t->check('a legacy-client host that checked in recently is skipped', isset($skip[1]));
$t->check('an agent-only host that checked in recently is skipped', isset($skip[2]));
$t->check('the newer of the two columns decides (agent newer)', isset($skip[3]));
$t->check('the newer of the two columns decides (legacy newer)', isset($skip[4]));
$t->check('a host with only old check-ins is pinged', !isset($skip[5]));
$t->check('a host that never checked in is pinged', !isset($skip[6]));
$t->check('the zero date is no check-in', !isset($skip[7]));
$t->check('an empty legacy column does not hide the agent check-in', isset($skip[8]));
$t->check('exactly the recent hosts are skipped', [1, 2, 3, 4, 8] === array_keys($skip));

$t->finish();
