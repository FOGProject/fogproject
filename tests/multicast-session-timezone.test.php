<?php
/**
 * Multicast start times in the session page and polling response (#2905).
 *
 * The handlers run on the fake database. Each case runs in a child process
 * because the polling handler ends the request with jsonSend().
 *
 * Usage: php tests/multicast-session-timezone.test.php
 */

use FOG\Base\FOGBase;
use FOG\Items\MulticastSession;
use FOG\Items\User;
use FOG\Pages\TaskManagement;

require __DIR__ . '/lib/fog-test-harness.php';

if (isset($argv[1])) {
    [$zone, $pref, $start] = json_decode($argv[1], true);
    FogTestHarness::boot('multicast-session-timezone');
    $db = FogTestHarness::fakeDb();
    $user = (new User())->set('id', 1)->set('name', 'fog');
    FogTestHarness::setStatic('FOGBase', 'FOGUser', $user);
    FogTestHarness::setStatic('FOGBase', 'TimeZone', $zone);
    FogTestHarness::setStatic('Authorization', '_permCache', [1 => ['task.view']]);
    $db->responder = static function ($sql, $params) use ($pref) {
        if (false !== strpos($sql, 'FROM `storageEpoch`')) {
            return ['seBoundary' => '2025-01-01 00:00:00', 'seZone' => 'Europe/Berlin'];
        }
        // These cases pin the TIME, so pin the 24-hour ISO format too (#3154).
        if (($params[':key'] ?? '') === FOGBase::TIME_FORMAT_PREF
            && 1 === ($params[':uid'] ?? 0)
        ) {
            return ['upValue' => 'iso'];
        }
        if (($params[':key'] ?? '') === FOGBase::TIMEZONE_PREF
            && 1 === ($params[':uid'] ?? 0)
        ) {
            return ['upValue' => $pref];
        }
        // BootPin::mayUseSession() reads the session id first (#3414).
        if (1 === preg_match('/^\s*SELECT\s+(DISTINCT\s+)?(`multicastSessions`\.)?`msID`/', $sql)) {
            return [['msID' => 1]];
        }
        return null;
    };
    // User initialization can probe for the epoch before the fixture is ready.
    FogTestHarness::setStatic('StorageEpoch', '_row', false);
    // An earlier read found no row, and that starts a pause.
    FogTestHarness::setStatic('FOGBase', '_nextRead', []);
    FOGBase::forgetDisplayPreferences();

    $queued = (int)MulticastSession::getQueuedState();
    $db->pdo->rowCount = 1;
    $db->pdo->countValue = 1;
    $db->pdo->rowFactory = static function ($columns) use ($start, $queued) {
        if (!in_array('msStartDateTime', $columns, true)) {
            return null;
        }
        return array_replace(
            array_fill_keys($columns, ''),
            [
                'msID' => 1,
                'msName' => 'Fixture',
                'msState' => $queued,
                'msStartDateTime' => $start
            ]
        );
    };

    $page = (new \ReflectionClass(TaskManagement::class))->newInstanceWithoutConstructor();
    $_GET['sessionid'] = '1';
    ob_start();
    $page->multicastSession();
    $html = ob_get_clean();
    preg_match('/<span id="multicast-session-start"([^>]*)>(.*?)<\/span>/s', $html, $match);
    preg_match('/ title="([^"]*)"/', $match[1] ?? '', $title);
    ob_start(static function ($json) use ($match, $title) {
        $session = json_decode($json, true)['session'] ?? [];
        return json_encode([
            'first' => isset($match[2]) ? html_entity_decode($match[2], ENT_QUOTES) : null,
            'firstNote' => html_entity_decode($title[1] ?? '', ENT_QUOTES),
            'poll' => $session['starttime'] ?? null,
            'pollNote' => $session['starttimeNote'] ?? ''
        ]);
    });
    // The endpoint ends the request with exit, so that exit is the verdict.
    FogTestHarness::markVerdict();
    $page->getMulticastSessionClients();
    // Never reached while the endpoint exits; stops a fall-through into the parent.
    FogTestHarness::verdict(0);
}

$t = new FogChecks();
$cases = [
    // Install zone, user override, stored value, displayed value, legacy.
    'UTC' => ['UTC', '', '2026-07-14 10:00:00', '2026-07-14 10:00:00', false],
    'Berlin summer' => ['Europe/Berlin', '', '2026-07-14 10:00:00', '2026-07-14 12:00:00', false],
    'Berlin winter' => ['Europe/Berlin', '', '2026-01-14 10:00:00', '2026-01-14 11:00:00', false],
    'user zone' => ['Europe/Berlin', 'America/New_York', '2026-07-14 02:00:00', '2026-07-13 22:00:00', false],
    'user UTC' => ['Europe/Berlin', 'UTC', '2026-07-14 10:00:00', '2026-07-14 10:00:00', false],
    'before boundary' => ['UTC', '', '2024-07-14 10:00:00', '2024-07-14 08:00:00', true],
    'near boundary' => ['UTC', '', '2025-01-01 05:00:00', '2025-01-01 04:00:00', true],
    'after boundary band' => ['Europe/Berlin', '', '2025-01-02 02:00:00', '2025-01-02 03:00:00', false],
    'NULL' => ['Europe/Berlin', '', null, '', false],
    'empty' => ['Europe/Berlin', '', '', '', false],
    'zero date' => ['Europe/Berlin', '', '0000-00-00 00:00:00', '', false],
    'invalid' => ['Europe/Berlin', '', 'not a date', '', false]
];

$details = [];
foreach ($cases as $label => [$zone, $pref, $start, $expected, $legacy]) {
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' '
        . escapeshellarg(json_encode([$zone, $pref, $start]));
    $detail = json_decode((string)shell_exec($command), true) ?? [];
    $details[$label] = $detail;
    $formatted = $expected . ($legacy ? ' *' : '');
    // The datetime format ends in the zone abbreviation (#3154); the zone is
    // pinned by the hour, so the abbreviation is dropped before comparing.
    $noZone = static function ($s) {
        return preg_replace('/ [A-Z][A-Za-z+0-9-]{0,5}( \*)?$/', '$1', (string)$s);
    };
    $t->check(
        "$label first paint and refresh display the expected time",
        $formatted === $noZone($detail['first'] ?? null) && $formatted === $noZone($detail['poll'] ?? null)
            && ($detail['firstNote'] ?? null) === ($detail['pollNote'] ?? null)
            && $legacy === !empty($detail['pollNote'])
    );
}

// Run the actual polling callback against the PHP fixtures when Node is
// available. Only the jQuery and DataTables calls unrelated to the start
// field are stubbed out.
$node = trim((string)shell_exec('command -v node 2>/dev/null'));
if ('' === $node) {
    echo "SKIP the browser timer check: node is not installed\n";
} else {
    $script = <<<'JS'
const fs = require('fs');
const vm = require('vm');
const assert = require('assert');
const src = fs.readFileSync(process.argv[1], 'utf8');
const details = JSON.parse(process.argv[2]);
for (const [label, detail] of Object.entries(details)) {
  const start = [];
  const root = {getAttribute: key => key === 'data-session-id' ? '1' : null};
  const stub = {data: () => ({}), registerTable: () => ({ready() {}})};
  for (const method of ['attr', 'css', 'eq', 'find', 'on', 'prop', 'text', 'toggleClass']) {
    stub[method] = () => stub;
  }
  const $ = selector => selector === '#multicast-session-start' ? {
    text(value) { start[0] = value; return this; },
    attr(name, value) { assert.strictEqual(name, 'title'); start[1] = value; }
  } : stub;
  $.each = (rows, callback) => rows.forEach((value, i) => callback(i, value));
  $.ajax = request => {
    assert.ok(request.url.endsWith('&sub=getMulticastSessionClients'));
    assert.strictEqual(request.data.sessionid, 1);
    request.success({session: {starttime: detail.poll, starttimeNote: detail.pollNote}});
  };
  let tick;
  vm.runInNewContext(src, {
    jQuery: $, Common: {node: 'task'},
    document: {getElementById: () => root, body: {contains: () => true}},
    setInterval(callback, ms) { assert.strictEqual(ms, 5000); tick = callback; }
  });
  assert.deepStrictEqual(start, [detail.first, detail.firstNote], label);
  start.length = 0;
  tick();
  assert.deepStrictEqual(start, [detail.first, detail.firstNote], label);
}
console.log('ok');
JS;
    $js = __DIR__ . '/../packages/web/management/js/fog/task/fog.task.multicastSession.js';
    $result = shell_exec(
        escapeshellarg($node) . ' -e ' . escapeshellarg($script) . ' '
        . escapeshellarg($js) . ' ' . escapeshellarg(json_encode($details)) . ' 2>&1'
    );
    $t->check('initial load and 5-second poll render the same start field', 'ok' === trim((string)$result));
    if ('ok' !== trim((string)$result)) {
        echo $result;
    }
}

$t->finish();
