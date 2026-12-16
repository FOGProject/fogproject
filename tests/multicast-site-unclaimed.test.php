<?php
/**
 * The unclaimed-session notice for a site child (#2892, S5).
 *
 * A child is sent by its site node's own FOGMulticastManager. When that daemon
 * is down, or the node was deleted, nothing sends the session and nothing says
 * so. Pinned here:
 *  - MulticastSession::isUnclaimed(): true for an active session with a
 *    parent and no sender that started more than two cycles of
 *    MULTICASTSLEEPTIME ago, false at exactly two cycles, false once claimed,
 *    false with no parent, false when over; a child whose node became NULL is
 *    flagged, with its own words;
 *  - the master daemon logs one line for such a session, not one a pass, and
 *    logs it again if the condition returns;
 *  - the Active Multicast Tasks grid draws the notice escaped: a node name
 *    with markup in it reaches the page as text (needs node; skipped without).
 *
 * The daemon part drives the real private method over the fake database of
 * tests/lib/two-group-fixture.php.
 *
 * Usage: php tests/multicast-site-unclaimed.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

use FOG\Items\MulticastSession;
use FOG\Service\MulticastManager;
use FOG\Service\MulticastTask;

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('multicast-site-unclaimed');
$db = FogTestHarness::fakeDb();
require __DIR__ . '/lib/two-group-fixture.php';

$t = new FogChecks();

$queued = (int)MulticastSession::getQueuedState();
$complete = (int)MulticastSession::getCompleteState();
$now = 1800000000;
$sleep = 10;
// Written the way the session writers write it: niceDate(), in the storage
// zone -- not PHP's date.timezone, which the old strtotime() read assumed.
$started = static function (int $secondsAgo) use ($now): string {
    return (new \DateTime('@' . ($now - $secondsAgo)))
        ->setTimezone(\FOG\Base\FOGBase::storageTimeZone())
        ->format('Y-m-d H:i:s');
};
$child = [
    'stateID' => $queued, 'parentID' => 5, 'sendernode' => null,
    'starttime' => $started(0),
];
$flag = static function (array $over, int $ago) use ($child, $started, $now, $sleep): bool {
    return MulticastSession::isUnclaimed(
        $over + ['starttime' => $started($ago)] + $child,
        $now,
        $sleep
    );
};

// --- the rule -------------------------------------------------------------
$t->check('one second over two cycles: unclaimed', true === $flag([], 2 * $sleep + 1));
$t->check('exactly two cycles: not yet', false === $flag([], 2 * $sleep));
$t->check('one cycle: not yet', false === $flag([], $sleep));
// PHP's own zone far from the storage zone: the window must not move.
$phpZone = date_default_timezone_get();
date_default_timezone_set(
    'Pacific/Kiritimati' === \FOG\Base\FOGBase::storageTimeZone()->getName()
        ? 'Pacific/Pago_Pago'
        : 'Pacific/Kiritimati'
);
$t->check(
    'the rule reads the start in the storage zone, whatever PHP\'s zone is',
    true === $flag([], 2 * $sleep + 1) && false === $flag([], $sleep)
);
date_default_timezone_set($phpZone);
$t->check('a claimed child is not flagged', false === $flag(['sendernode' => 7], 600));
$t->check('a sender of 0 (the old "none") is unclaimed', true === $flag(['sendernode' => 0], 600));
$t->check('a session with no parent is never flagged', false === $flag(['parentID' => null], 600));
$t->check('a parent of 0 is never flagged', false === $flag(['parentID' => 0], 600));
$t->check('a finished child is not flagged', false === $flag(['stateID' => $complete], 600));
$t->check(
    'a child without a start field is not flagged',
    !MulticastSession::isUnclaimed(['stateID' => $queued, 'parentID' => 5], $now, $sleep)
);
foreach ([
    'NULL' => null,
    'blank' => ' ',
    'malformed' => 'not a date',
    'relative' => 'yesterday',
    'zero date' => '0000-00-00',
    'zero datetime' => '0000-00-00 00:00:00',
    'zero year' => '0000-01-01 00:00:00',
    'partial zero date' => '2025-01-00 00:00:00',
    'calendar rollover' => '2025-02-30 12:00:00',
    'hour rollover' => '2025-02-28 24:00:00',
    'embedded NUL' => "2025-02-28\0 00:00:00",
] as $label => $invalidStart) {
    $t->check("$label start does not flag a child", !$flag(['starttime' => $invalidStart], 60));
}
$t->check(
    'a child whose node became NULL is flagged like any other, with its own words',
    true === $flag(['nodeID' => null], 600)
    && false !== strpos(MulticastSession::unclaimedNotice(''), 'deleted')
    && false !== strpos(MulticastSession::unclaimedNotice('Site7'), 'Site7')
    && false !== strpos(MulticastSession::unclaimedNotice('Site7'), 'FOGMulticastManager')
);
$notice = MulticastSession::unclaimedNotice('Site7');
$t->check(
    'the notice names both causes: the daemon is not running, or the image is missing',
    false !== strpos($notice, 'FOGMulticastManager is not running')
    && false !== strpos($notice, 'image is missing')
);

// --- the daemon logs one line ---------------------------------------------
// Stored in UTC, displayed one or two hours ahead of UTC. Treating the
// displayed start as storage time would hide both unclaimed children.
FogTestHarness::setStatic('StorageEpoch', '_row', [
    'seBoundary' => '2025-01-01 00:00:00', 'seZone' => 'Europe/Berlin'
]);
FogTestHarness::setStatic('FOGBase', 'TimeZone', 'Europe/Berlin');
\FOG\Base\FOGBase::forgetDisplayPreferences();
$logFile = tempnam(sys_get_temp_dir(), 'mcunc');
MulticastTask::$log = $logFile;
register_shutdown_function(function () use ($logFile) {
    @unlink($logFile);
});
// The sleep time the daemon runs on.
FogTestHarness::setStatic('MulticastManager', 'zzz', $sleep);
FogTestHarness::setStatic('FOGBase', 'ips', ['10.0.0.5', '10.0.0.6', '10.0.0.7']);

/**
 * One session row for the fixture.
 *
 * @param int   $id     The session id.
 * @param array $values Columns to override.
 *
 * @return array
 */
function uncSession($id, array $values = [])
{
    return row('MulticastSession', array_merge([
        'msID' => $id, 'msName' => 'lab' . $id, 'msImage' => 7,
        'msBasePort' => 63100, 'msState' => 1, 'msNFSGroupID' => 4,
        'msShutdown' => 0, 'msFamily' => 0, 'msLogPath' => 'win',
        'msSessClients' => 0, 'msIsDD' => 1,
        // In the storage zone, as a session writer stores it (niceDate()).
        'msStartDateTime' => (new \DateTime('@' . (time() - 600)))
            ->setTimezone(\FOG\Base\FOGBase::storageTimeZone())
            ->format('Y-m-d H:i:s')
    ], $values));
}
// Session 10: the parent. 11: a child of node 7, unclaimed. 12: a child that
// node 7 sends. 13: a child whose node was deleted.
$GLOBALS['mcSessions'] = [
    uncSession(10),
    uncSession(11, ['msParentID' => 10, 'msNodeID' => 7]),
    uncSession(12, ['msParentID' => 10, 'msNodeID' => 7, 'msSenderNode' => 7]),
    uncSession(13, ['msParentID' => 10]),
];
$manager = (new \ReflectionClass(MulticastManager::class))->newInstanceWithoutConstructor();
$note = new \ReflectionMethod(MulticastManager::class, '_noteUnclaimed');
if (PHP_VERSION_ID < 80100) {
    $note->setAccessible(true);
}
$lines = static function () use ($logFile): array {
    return array_values(
        array_filter(
            explode("\n", (string)file_get_contents($logFile)),
            static function ($l) {
                return false !== strpos($l, 'FOGMulticastManager')
                    || false !== strpos($l, 'deleted');
            }
        )
    );
};
for ($pass = 0; $pass < 3; $pass++) {
    $note->invoke($manager);
}
$out = $lines();
$t->check(
    'three passes log two lines, one for each unclaimed child (11 and 13): ' . count($out),
    2 === count($out)
);
$t->check(
    'the line for 11 names its site node, node7',
    1 === count(array_filter($out, static function ($l) {
        return false !== strpos($l, 'lab11') && false !== strpos($l, 'node7');
    }))
);
$t->check(
    'the line for 13 says its node was deleted',
    1 === count(array_filter($out, static function ($l) {
        return false !== strpos($l, 'lab13') && false !== strpos($l, 'deleted');
    }))
);
$t->check(
    'the claimed child (12) and the parent (10) get no line',
    0 === count(array_filter($out, static function ($l) {
        return false !== strpos($l, 'lab12') || false !== strpos($l, 'lab10');
    }))
);
// Node 7 claims child 11: forgotten. It goes unclaimed again: reported again.
$GLOBALS['mcSessions'][1] = uncSession(11, ['msParentID' => 10, 'msNodeID' => 7, 'msSenderNode' => 7]);
$note->invoke($manager);
$GLOBALS['mcSessions'][1] = uncSession(11, ['msParentID' => 10, 'msNodeID' => 7]);
$note->invoke($manager);
$note->invoke($manager);
$t->check(
    'a child that was claimed and goes unclaimed again is reported again, once: ' . count($lines()),
    3 === count($lines())
);

// --- the grid escapes the notice ------------------------------------------
$node = trim((string)shell_exec('command -v node 2>/dev/null'));
if ('' === $node) {
    echo "SKIP the grid escape check: node is not installed\n";
} else {
    $web = dirname(__DIR__) . '/packages/web/management/js/fog';
    $script = <<<'JS'
const fs = require('fs');
const common = fs.readFileSync(process.argv[1], 'utf8');
const list = fs.readFileSync(process.argv[2], 'utf8');
const esc = common.match(/\$\.escapeHtml = (function\(str\) \{[\s\S]*?\n\})/);
if (!esc) { console.log('NOESC'); process.exit(0); }
const $ = {};
$.escapeHtml = new Function('return (' + esc[1] + ');')();
// The status column's render function, by the class it writes.
const at = list.indexOf('unclaimed-notice');
const start = list.lastIndexOf('render: function', at);
if (at < 0 || start < 0) { console.log('NORENDER'); process.exit(0); }
let depth = 0, end = -1;
for (let i = list.indexOf('{', start); i < list.length; i++) {
  if (list[i] === '{') depth++;
  if (list[i] === '}' && --depth === 0) { end = i; break; }
}
const render = new Function('$', 'return (function(data, type, row) ' +
  list.slice(list.indexOf('{', start), end + 1) + ');')($);
const hostile = '<img src=x onerror=alert(1)> Site node <b>"x"</b> has not started';
console.log(JSON.stringify({
  hostile: render('', 'display', {taskstateicon: 'x', unclaimed: hostile}),
  none: render('', 'display', {taskstateicon: 'x', unclaimed: ''}),
  icon: render('', 'display', {taskstateicon: '"><img src=x onerror=alert(1)>', unclaimed: ''})
}));
JS;
    $json = (string)shell_exec(
        escapeshellarg($node) . ' -e ' . escapeshellarg($script) . ' '
        . escapeshellarg($web . '/fog.common.js') . ' '
        . escapeshellarg($web . '/task/fog.task.list.js') . ' 2>&1'
    );
    $got = json_decode(trim($json), true);
    $t->check('the status column render function was found: ' . trim($json), is_array($got));
    if (is_array($got)) {
        $t->check(
            'a node name with markup reaches the page as text, not as an element',
            false === strpos($got['hostile'], '<img')
            && false === strpos($got['hostile'], '<b>')
            && false !== strpos($got['hostile'], '&lt;img')
        );
        $t->check(
            'a session with no notice draws only the state icon',
            '<i class="fas fa-x"></i>' === $got['none']
        );
        $t->check(
            'a state icon with markup is escaped, as the other columns do (E3)',
            false === strpos($got['icon'], '<img') && false !== strpos($got['icon'], '&lt;img')
        );
    }
}

$t->finish();
