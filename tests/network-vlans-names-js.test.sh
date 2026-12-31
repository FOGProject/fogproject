#!/bin/bash
#
# The VLANs table and the names added on DNS Names in the browser (#4205).
#
# This EXECUTES the two page scripts with the real fog.common.js, jQuery,
# DataTables and Bootstrap on a DOM (jsdom), on the HTML and the rows that
# NetworkManagement makes. Only the server and the clock are stand-ins, so no
# check waits for a poll. It checks that:
#  - no row has a button, and Remove selected follows the ticked rows;
#  - the yellow line follows the last good answer of the list, and Confirm in
#    it sends one post;
#  - a poll keeps the ticks, the search and the sort, and a poll that
#    fails keeps the rows and shows no message;
#  - the seconds count from the answer, also after a sort;
#  - Add and Remove load the list again and not the page, and a refusal keeps
#    the dialog, its text and the reason;
#  - the recent name requests are one table after each load of the names, and
#    the same answer leaves it alone (#4298);
#  - numbers and addresses sort by value, and a value with a tag is text.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node, php or jsdom missing the test FAILS if CI is
# set, and prints SKIP otherwise.
#
# Usage: sh tests/network-vlans-names-js.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u

ROOT="$(cd "$(dirname "$0")/.." && pwd)"

missing() {
    if [ -n "${CI:-}" ]; then
        echo "FAIL: $1"
        exit 1
    fi
    echo "SKIP: $1"
    exit 0
}

command -v node >/dev/null 2>&1 || missing "node is not installed"
command -v php >/dev/null 2>&1 || missing "php is not installed"

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT

cat >"$WORK/.fognetwork" <<'EOF'
NET_hostname='fog.example.com'
PKI_san_dns_names='fogserver installer.example.com'
PKI_san_ip_addresses='192.0.2.10'
NET_extra_server_names='added.example.com second.example.com'
EOF

cat >"$WORK/draw.php" <<'PHPEOF'
<?php
define('FOG_BASE_DIR', getenv('FOG_TEST_BASE'));
require_once getenv('FOG_TEST_ROOT') . '/tests/lib/fog-test-harness.php';
FogTestHarness::boot('network-vlans-names-js');
$db = FogTestHarness::fakeDb();
$user = (new \FOG\Items\User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
$as = static function (string $permission) {
    FogTestHarness::setStatic('Authorization', '_registry', null);
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => [$permission]]);
};

/** A row of networkVlans. */
$vlan = static function (int $id, int $vid, string $address, string $state, string $action = 'add', array $more = []): array {
    return $more + [
        'nvID' => $id, 'nvParent' => 'eno1', 'nvVID' => $vid, 'nvAddress' => $address, 'nvState' => $state,
        'nvAction' => $action, 'nvConfirm' => 0, 'nvDeadline' => null, 'nvMessage' => '', 'nvCreatedBy' => 3,
        'nvCreatedAt' => '2026-12-28 00:00:00', 'nvUpdatedAt' => null
    ];
};
$soon = ['nvDeadline' => gmdate('Y-m-d H:i:s', time() + 118)];
$vlans = [
    'still' => [
        $vlan(1, 50, '10.0.0.10/24', 'confirmed'),
        $vlan(2, 9, '10.0.0.9/24', 'confirmed'),
        $vlan(3, 1000, '10.0.0.100/24', 'failed', 'add', ['nvParent' => '<b>eno2</b>', 'nvMessage' => '<b>late</b>'])
    ],
    'states' => [
        $vlan(11, 11, '10.0.11.1/24', 'pending'),
        $vlan(12, 12, '10.0.12.1/24', 'applying'),
        $vlan(13, 13, '10.0.13.1/24', 'awaiting', 'add', $soon),
        $vlan(14, 14, '10.0.14.1/24', 'confirmed'),
        $vlan(15, 15, '10.0.15.1/24', 'confirmed', 'remove'),
        $vlan(16, 16, '10.0.16.1/24', 'removing', 'remove'),
        $vlan(17, 17, '10.0.17.1/24', 'rolledback'),
        $vlan(18, 18, '10.0.18.1/24', 'failed'),
        $vlan(19, 19, '10.0.19.1/24', 'removed', 'remove')
    ],
    'add' => [$vlan(1, 50, '10.0.0.10/24', 'confirmed'), $vlan(4, 20, '10.0.20.2/24', 'awaiting', 'add', $soon)],
    'sent' => [
        $vlan(1, 50, '10.0.0.10/24', 'confirmed'),
        $vlan(4, 20, '10.0.20.2/24', 'awaiting', 'add', $soon + ['nvConfirm' => 1])
    ],
    'done' => [$vlan(1, 50, '10.0.0.10/24', 'confirmed'), $vlan(4, 20, '10.0.20.2/24', 'confirmed')],
    'remove' => [$vlan(1, 50, '10.0.0.10/24', 'awaiting', 'remove', $soon)]
];
/** A row of networkNameRequests, with the name of the user who asked. */
$request = static function (int $id, string $name, string $state, string $message = ''): array {
    return [
        'nnrID' => $id, 'nnrAction' => 'add', 'nnrName' => $name, 'nnrRequestedBy' => 3, 'uName' => '<b>who</b>',
        'nnrRequestedAt' => '2026-12-28 00:00:00', 'nnrState' => $state, 'nnrMessage' => $message, 'nnrDoneAt' => null
    ];
};
$listed = [];
$db->responder = static function ($sql) use (&$listed, $request) {
    if (false !== strpos($sql, 'FROM `networkVlans`')) {
        return $listed;
    }
    if (false !== strpos($sql, 'FROM `networkNameRequests`')) {
        $open = $request(5, 'open.example.com', 'pending', '<b>m</b>');
        return false !== strpos($sql, "'pending','applying'")
            ? [$open] : [$open, $request(4, 'added.example.com', 'applied')];
    }
    return null;
};

$GLOBALS['node'] = 'network';
$GLOBALS['sub'] = 'netdns';
$page = new \FOG\Pages\NetworkManagement();
if (isset($argv[1])) {
    // The real answer of the list, for a user with this permission.
    $as($argv[1]);
    $page->getnetdnsnames();
    exit;
}
$call = static function (string $method, ...$arguments) use ($page) {
    $method = new \ReflectionMethod($page, $method);
    if (PHP_VERSION_ID < 80100) {
        $method->setAccessible(true);
    }
    ob_start();
    $answer = $method->invoke($page, ...$arguments);
    $drawn = ob_get_clean();
    return is_array($answer) ? $answer : $drawn . $answer;
};
$out = ['rows' => []];
$as('settings.view');
$out['names view'] = $call('netdns');
$as('*');
$out['names'] = $call('netdns');
$out['names external'] = $call('_dnsEditCards', ['external' => true, 'extra' => []], true);
$out['names none'] = $call('_dnsEditCards', ['external' => false, 'extra' => []], true);
// This computer can be one with no netplan and no NetworkManager, so the page
// itself is drawn for the parts that every system has.
$out['vlans page'] = $call('netvlans');
$out['vlans'] = '<div id="vlans">' . $call('_vlansTable', true) . $call('_vlanRemoveModal') . $call('_vlanAddModal') . '</div>';
$out['vlans unsupported'] = $call('_vlansTable', false);
foreach ($vlans as $name => $listed) {
    $out['rows'][$name] = $call('_vlanRows', (new \FOG\Managers\NetworkVlanManager())->listing());
}
while (ob_get_level()) {
    ob_end_clean();
}
echo json_encode($out);
PHPEOF

draw() {
    FOG_TEST_ROOT="$ROOT" FOG_TEST_BASE="$WORK" php "$WORK/draw.php" "$@" 2>>"$WORK/errors"
}
draw >"$WORK/pages.json"
draw network.dns >"$WORK/names.json"
draw settings.view >"$WORK/refused.json"

grep -q '"remove":\[' "$WORK/pages.json" && grep -q '"requests":' "$WORK/names.json" || {
    echo "FAIL: NetworkManagement drew no tables"
    cat "$WORK/errors" "$WORK/pages.json" "$WORK/names.json"
    exit 1
}

node - "$ROOT" "$WORK" <<'NODEEOF'
const fs = require('fs');
const path = require('path');
const [ROOT, WORK] = process.argv.slice(2);
const JSDIR = path.join(ROOT, 'packages/web/management/js');

const jsdom = require(ROOT + '/tests/lib/find-jsdom.js')(ROOT);
if (!jsdom) {
  console.log((process.env.CI ? 'FAIL' : 'SKIP') + ': jsdom is not installed');
  process.exit(process.env.CI ? 1 : 0);
}
const pages = JSON.parse(fs.readFileSync(path.join(WORK, 'pages.json'), 'utf8'));
const names = JSON.parse(fs.readFileSync(path.join(WORK, 'names.json'), 'utf8'));
const refused = fs.readFileSync(path.join(WORK, 'refused.json'), 'utf8');

let failures = 0;
function same(name, want, got) {
  if (JSON.stringify(want) === JSON.stringify(got)) {
    console.log('ok  ' + name);
  } else {
    console.log('FAIL: ' + name + ' (want ' + JSON.stringify(want) + ', got ' + JSON.stringify(got) + ')');
    failures++;
  }
}
const settle = function(ms) {
  return new Promise(function(done) { setTimeout(done, ms || 40); });
};
const copy = function(value) { return JSON.parse(JSON.stringify(value)); };
// The rows of one state of the server. The seconds are the same on each run.
const rowsOf = function(name) {
  return copy(pages.rows[name]).map(function(row) {
    row.left = row.left === null ? null : 118;
    return row;
  });
};
const POLL_ERROR = 'The list could not be refreshed. FOG tries again.';
const PAGES = {
  vlans: {table: '#vlansTable', script: 'netvlans', list: 'netvlans'},
  names: {table: '#netdnsNamesTable', script: 'netdns', list: 'getnetdnsnames'}
};

/** One page, with every request that it sends. */
async function open(kind, opts) {
  opts = opts || {};
  const dom = new jsdom.JSDOM('<!doctype html><body><input type="hidden" id="pageLength" value="10">'
    + (opts.html || pages[kind]) + '</body>', {
    runScripts: 'outside-only',
    pretendToBeVisual: true,
    virtualConsole: new jsdom.VirtualConsole(),
    url: 'https://fog.example/fog/management/index.php?node=network&sub=' + PAGES[kind].script
  });
  const win = dom.window;
  win.Pace = {track: function(fn) { fn(); }, ignore: function(fn) { fn(); }};
  const run = function(rel) {
    win.eval(fs.readFileSync(path.join(JSDIR, rel), 'utf8'));
  };
  ['jquery.min.js', 'bootstrap5.bundle.min.js', 'moment.min.js', 'datatables.min.js', 'dataTables.dateTime.min.js',
    'fog/fog.conditional.fields.js'].forEach(run);
  const $ = win.$;
  // What the server has: a test changes it between two requests. With status
  // set the list fails, and with hold set its answer waits in held. With
  // holdLayout set the saved layout of the recent requests waits in layouts.
  const page = {win: win, $: $, rows: opts.rows || [], pending: !!opts.pending, requests: names.requests, status: opts.status,
    hold: !!opts.hold, held: [], globals: 0, loads: 0, sent: [], toasts: [], reloads: 0, now: 1000000, timers: [], limits: [],
    holdLayout: !!opts.holdLayout, layouts: [], errors: []};
  win.addEventListener('error', function(e) { page.errors.push(e.message); });
  win.console.error = function() {};
  $(win.document).on('ajaxSend', function() { page.globals++; });
  $.ajaxTransport('+*', function(request) {
    return {
      send: function(headers, complete) {
        const sub = (/[?&]sub=(\w+)/.exec(request.url) || [])[1] || '';
        const post = request.type.toUpperCase() === 'POST';
        const reply = function(status, answer) {
          complete(status, 'x', {text: JSON.stringify(answer)}, 'Content-Type: application/json');
        };
        const drop = function() { complete(0, 'error', {}, ''); };
        if (!post && /netdnsRequestsTable/.test(request.url)) {
          const layout = function() { reply(200, {}); };
          if (page.holdLayout) {
            page.layouts.push(layout);
          } else {
            setTimeout(layout, 1);
          }
          return;
        }
        if (!post && sub === PAGES[kind].list && (kind === 'names' || /[?&]list=1/.test(request.url))) {
          page.loads++;
          const answer = kind === 'names' ? {data: copy(page.rows), requests: page.requests}
            : {data: copy(page.rows), pending: page.pending};
          const go = function() {
            if (page.status === 0) {
              drop();
            } else if (page.status) {
              reply(page.status, {error: 'no'});
            } else {
              reply(200, answer);
            }
          };
          if (page.hold) {
            page.held.push(go);
          } else {
            setTimeout(go, 1);
          }
          return;
        }
        if (!post || sub !== PAGES[kind].script) {
          reply(200, {});
          return;
        }
        page.sent.push({data: Object.fromEntries(new URLSearchParams(request.data || '')), reply: reply, drop: drop});
      },
      abort: function() {}
    };
  });
  // It starts the lists that the server printed, so the server is there first.
  run('fog/fog.common.js');
  $.fx.off = true;
  $.reloadKeepingToasts = function() { page.reloads++; };
  $.notifyFromAPI = function(answer, jqXHR) { page.toasts.push([jqXHR.status, answer && (answer.msg || answer.error)]); };
  $.notify = function(title, text, type) { page.toasts.push([title, text, type]); };
  // The clock. Only the timer of the page is held; the short ones of the
  // libraries run.
  const interval = win.setInterval;
  win.setInterval = function(fn, ms) {
    if (ms !== 1000) {
      return interval.apply(win, arguments);
    }
    page.timers.push(fn);
    return -1;
  };
  win.Date.now = function() { return page.now; };
  // The limit of a poll runs when a test says so.
  const timeout = win.setTimeout;
  win.setTimeout = function(fn, ms) {
    if (ms !== 10000) {
      return timeout.apply(win, arguments);
    }
    page.limits.push(fn);
    return -1;
  };
  run('fog/network/fog.network.' + PAGES[kind].script + '.js');

  const table = PAGES[kind].table;
  page.api = function() { return $(table).DataTable(); };
  page.ids = function() { return $(table + ' tbody tr[id]').toArray().map(function(tr) { return tr.id; }); };
  page.row = function(id) { return $(win.document.getElementById(id)); };
  page.cell = function(id, at) { return page.row(id).children().eq(at).text(); };
  page.column = function(at) {
    return $(table + ' tbody tr').toArray().map(function(tr) { return $(tr).children().eq(at).text(); });
  };
  page.sort = function(at, dir) {
    page.api().order([at, dir || 'asc']).draw();
    return page.column(at);
  };
  page.last = function() { return page.sent[page.sent.length - 1]; };
  // A real click: jQuery's trigger() also runs the handlers of a button that is off.
  page.click = function(sel) { $(sel)[0].click(); };
  page.tick = async function() {
    Array.from(arguments).forEach(function(id) { page.row(id).children().first().trigger('click'); });
    await settle(10);
  };
  page.ticked = function() {
    return page.api().rows({selected: true}).data().toArray().map(function(row) { return row.id; });
  };
  page.on = function() {
    return $('.btn-actionbox button[id]').toArray().filter(function(b) { return !b.disabled; })
      .map(function(b) { return b.id; });
  };
  page.shows = function(modal) { return $(modal).hasClass('show'); };
  // The yellow line: its texts and whether Confirm is on, or null.
  page.line = function() {
    return $('#vlansWaiting').hasClass('d-none') ? null
      : [$('#vlansWaitingText').text(), $('#vlansWaitingLeft').text(), !$('#vlanConfirm').prop('disabled')];
  };
  page.note = function() { return $('#vlansPollNote').hasClass('d-none') ? '' : $('#vlansPollNote').text(); };
  // Some seconds of the clock, then the answers.
  page.wait = async function(seconds) {
    for (let i = 0; i < seconds; i++) {
      page.now += 1000;
      page.timers.forEach(function(fn) { fn(); });
    }
    await settle(10);
  };
  await settle();
  return page;
}
const NEW = 'The new VLAN eno1.20 waits for confirmation.';
const refreshRows = function(p) {
  p.$('.dt-buttons button').filter(function() { return /Refresh/.test(p.$(this).text()); })[0].click();
};
const left = function(seconds) { return 'Seconds left to confirm: ' + seconds; };

async function vlans() {
  // ------------------------------------------------- the page, with no change
  let p = await open('vlans', {rows: rowsOf('still')});
  same('VLANs: the rows as the server sent them', ['1', '2', '3'], p.ids());
  same('no row has a button, and there is a cell for each header', [0, 7, 7],
    [p.$('#vlansTable button').length, p.$('#vlansTable thead th').length, p.row(1).children().length]);
  same('the table has no Confirm, no line and no note', [0, null, ''],
    [p.$('.btn-actionbox #vlanConfirm').length, p.line(), p.note()]);
  same('an empty message and no seconds are a dash', ['—', '—'], [p.cell(1, 5), p.cell(1, 6)]);
  same('a tag in a parent or a message is text', ['<b>eno2</b>.1000', '<b>eno2</b>', '<b>late</b>', 0],
    [p.cell(3, 0), p.cell(3, 1), p.cell(3, 5), p.$('#vlansTable tbody b').length]);
  await p.wait(30);
  same('with nothing open the list is asked for once', 1, p.loads);
  p = await open('vlans', {rows: rowsOf('still').map(function(row) { row.address = '<b>a</b>'; return row; })});
  same('a tag in an address is text', ['<b>a</b>', 0], [p.cell(1, 3), p.$('#vlansTable tbody b').length]);
  p = await open('vlans', {html: pages['vlans page'], rows: rowsOf('still')});
  same('the page itself has the table, and Confirm only in the line', [3, 1, 0],
    [p.ids().length, p.$('#vlansWaiting #vlanConfirm').length, p.$('.btn-actionbox #vlanConfirm').length]);
  p = await open('vlans', {html: '<div class="alert alert-warning">no</div>'});
  same('with no table the script asks for nothing', [0, 0], [p.loads, p.timers.length]);

  // -------------------------------------------------------- sorting by value
  p = await open('vlans', {rows: rowsOf('still')});
  same('VLAN 9 is before 50 and 1000', ['9', '50', '1000'], p.sort(2));
  same('10.0.0.9 is before 10.0.0.10', ['10.0.0.9/24', '10.0.0.10/24', '10.0.0.100/24'], p.sort(3));
  p = await open('vlans', {rows: rowsOf('states').slice(1, 5).map(function(row, i) {
    row.left = [null, 9, 100, 30][i];
    return row;
  })});
  same('Seconds left sorts by number', ['—', '9', '30', '100'], p.sort(6));

  // --------------------------------------------- Remove and the ticked rows
  p = await open('vlans', {rows: rowsOf('states')});
  same('nothing ticked: only Add is on, and Remove says why', [['vlanAdd'], 'Select one confirmed VLAN'],
    [p.on(), p.$('#vlanRemove').attr('title')]);
  for (let id = 11; id <= 19; id++) {
    await p.tick(id);
    same('Remove for one ticked row, "' + p.cell(id, 4) + '"', [[id], id === 14], [p.ticked(), p.on().includes('vlanRemove')]);
    await p.tick(id);
  }
  p = await open('vlans', {rows: rowsOf('still')});
  await p.tick(1);
  same('one confirmed row', ['vlanRemove', 'vlanAdd'], p.on());
  await p.tick(2);
  same('two confirmed rows', ['vlanAdd'], p.on());
  p = await open('vlans', {html: pages['vlans unsupported'], rows: rowsOf('still')});
  await p.tick(1);
  same('a system with no VLANs still has Remove, and no Add', ['vlanRemove'], p.on());

  // ---------------------------------------------------------- the yellow line
  p = await open('vlans', {rows: rowsOf('add'), pending: true});
  same('an add that waits shows in the line', [[NEW, left(118), true], '118'], [p.line(), p.cell(4, 6)]);
  same('the status is the text and not the seconds', ['status', 0],
    [p.$('#vlansWaitingText').attr('role'), p.$('#vlansWaitingText').find('#vlansWaitingLeft').length]);
  p.hold = true;
  await p.wait(5);
  same('both counts go down once a second', [left(113), '113'], [p.line()[1], p.cell(4, 6)]);
  p.sort(2, 'desc');
  p.sort(2);
  same('a sort does not start the count again', [left(113), '113'], [p.line()[1], p.cell(4, 6)]);
  p.api().search('nothing').draw();
  await p.wait(2);
  same('a search that hides the row keeps the line', [[], [NEW, left(111), true]], [p.ids(), p.line()]);
  p.api().search('span').draw();
  same('a search does not find the markup of the seconds', [], p.ids());
  p.api().search('').draw();
  same('and the count of the row went on', '111', p.cell(4, 6));
  await p.wait(200);
  same('the count stops at 0', [left(0), '0'], [p.line()[1], p.cell(4, 6)]);

  p = await open('vlans', {rows: rowsOf('add'), pending: true});
  const status = p.$('#vlansWaitingText')[0].firstChild;
  const confirm = p.$('#vlanConfirm')[0];
  p.rows[1].left = 100;
  await p.wait(3);
  same('a poll changes the seconds', [2, left(100), '100'], [p.loads, p.line()[1], p.cell(4, 6)]);
  same('and keeps the button and the text of the status', [true, true],
    [p.$('#vlanConfirm')[0] === confirm && confirm.isConnected, p.$('#vlansWaitingText')[0].firstChild === status]);
  p.api().search('nothing').draw();
  p.click('#vlanConfirm');
  p.click('#vlanConfirm');
  same('two quick clicks send one post, with no ticked row and no dialog', [1, {action: 'confirm', id: '4'}, 0],
    [p.sent.length, p.last().data, p.$('.modal.show').length]);
  await p.wait(3);
  same('Confirm is off while the post runs, also after a poll', false, p.line()[2]);
  p.api().search('').draw();
  let loads = p.loads;
  p.last().reply(422, {error: 'The time to confirm is over.'});
  same('a refused Confirm is on again, and the list is asked for at once', [true, loads + 1], [p.line()[2], p.loads]);
  await settle(10);
  same('the change still waits: the line stays, with the message', [[NEW, left(100), true], [[422, 'The time to confirm is over.']]],
    [p.line(), p.toasts]);
  p.click('#vlanConfirm');
  p.last().drop();
  await settle(10);
  same('Confirm with no answer is on again', [2, true], [p.sent.length, p.line()[2]]);
  p.click('#vlanConfirm');
  p.hold = true;
  loads = p.loads;
  p.rows = rowsOf('sent');
  p.last().reply(200, {msg: 'The confirmation was sent.'});
  same('after a good Confirm the line stays with the button off until the list answers', [loads + 1, false], [p.loads, p.line()[2]]);
  p.$('#vlanConfirm').trigger('click');
  p.held.pop()();
  await settle(10);
  same('then the line goes away, also while the row still waits', [null, 'Waiting for confirmation', 3],
    [p.line(), p.cell(4, 4), p.sent.length]);
  p.hold = false;
  p.rows = rowsOf('done');
  p.pending = false;
  await p.wait(3);
  same('the row is Confirmed with no page load', ['Confirmed', '—', null, 0], [p.cell(4, 4), p.cell(4, 6), p.line(), p.reloads]);
  loads = p.loads;
  await p.wait(30);
  same('and the poll ends', loads, p.loads);
  same('the button was never another one', true, p.$('#vlanConfirm')[0] === confirm);

  p = await open('vlans', {rows: rowsOf('remove'), pending: true});
  same('a removal that waits has its own text', 'The removal of eno1.50 waits for confirmation.', p.line()[0]);
  p = await open('vlans', {rows: rowsOf('remove').map(function(row) { row.name = '<b>$&</b>'; return row; }), pending: true});
  same('a name in the line is text', ['The removal of <b>$&</b> waits for confirmation.', 0],
    [p.line()[0], p.$('#vlansWaiting b').length]);

  // ----------------------------------------------------------------- the poll
  const many = [];
  for (let i = 1; i <= 25; i++) {
    many.push(Object.assign(rowsOf('done')[0], {id: i, vid: i, name: 'eno1.' + i}));
  }
  p = await open('vlans', {rows: copy(many), pending: true});
  p.api().order([2, 'desc']).search('eno1.1').draw();
  same('all rows that match, with no pages', [11, '19', 0], [p.ids().length, p.ids()[0], p.$('.dt-paging, .dt-length').length]);
  await p.tick(14);
  p.click('#vlanRemove');
  await settle();
  p.rows[13].message = 'new';
  await p.wait(3);
  same('a poll brings the new values', [2, 'new'], [p.loads, p.cell(14, 5)]);
  same('and keeps the tick, the search and the sort', [[14], 'eno1.1', '2,desc', 11, '19'],
    [p.ticked(), p.api().search(), p.api().order().join(), p.ids().length, p.ids()[0]]);
  same('the ticked row is still marked, and Remove is on', [true, true], [p.row(14).hasClass('selected'), p.on().includes('vlanRemove')]);
  p.rows[13].mayRemove = false;
  p.rows[13].name = 'eno1.99';
  await p.wait(3);
  same('Remove goes off when the ticked row changes its state', [[14], ['vlanAdd']], [p.ticked(), p.on()]);
  p.api().rows().deselect();
  p.rows.splice(13, 1);
  await p.wait(3);
  same('with nothing ticked a poll ticks nothing', [], p.ticked());
  p.$('#vlan-typed').val('eno1.14').trigger('input');
  p.click('#vlanRemoveConfirm');
  same('the open Remove dialog keeps its row', ['eno1.14', {action: 'remove', id: '14', typed: 'eno1.14'}],
    [p.$('#vlan-remove-name').text(), p.last().data]);

  p = await open('vlans', {rows: rowsOf('add'), pending: true});
  await p.tick(1);
  p.status = 0;
  await p.wait(3);
  same('a poll with no answer keeps the rows, the tick and the line, and says so with no message',
    [['1', '4'], [1], [NEW, left(115), true], POLL_ERROR, []], [p.ids(), p.ticked(), p.line(), p.note(), p.toasts]);
  p.status = 500;
  p.globals = 0;
  await p.wait(3);
  same('a poll that fails is asked again, and runs no global handler', [3, POLL_ERROR, [], 0],
    [p.loads, p.note(), p.toasts, p.globals]);
  p.status = undefined;
  await p.wait(3);
  same('a good answer takes the note away', [4, ''], [p.loads, p.note()]);
  p.hold = true;
  await p.wait(6);
  same('a poll that hangs is the only one', [5, ''], [p.loads, p.note()]);
  p.limits.pop()();
  same('after its time limit the note shows, and the rows and the line stay', [POLL_ERROR, ['1', '4'], [NEW, left(112), true]],
    [p.note(), p.ids(), p.line()]);
  await p.wait(3);
  same('and the list is asked for again', 6, p.loads);

  p = await open('vlans', {rows: rowsOf('add'), pending: true, status: 500});
  same('a first load that fails', [[], null, POLL_ERROR], [p.ids(), p.line(), p.note()]);
  p.status = undefined;
  await p.wait(3);
  same('a good poll then fills the table and the line, each row once', [['1', '4'], [NEW, left(118), true], ''],
    [p.ids(), p.line(), p.note()]);

  p = await open('vlans', {rows: rowsOf('add'), pending: true});
  p.status = 0;
  refreshRows(p);
  same('Refresh empties the table and keeps the line', [[], [NEW, left(118), true]], [p.ids(), p.line()]);
  await settle(10);
  await p.wait(1);
  same('a Refresh that fails keeps the line and Confirm', [[], [NEW, left(117), true], POLL_ERROR], [p.ids(), p.line(), p.note()]);
  p.status = undefined;
  await p.wait(2);
  same('and the next poll brings the rows', [['1', '4'], ''], [p.ids(), p.note()]);

  // ---------------------------------------------------------------------- Add
  p = await open('vlans', {rows: rowsOf('still')});
  p.click('#vlanAdd');
  await settle();
  p.$('#vlan-vid').val('5000');
  p.click('#vlanSave');
  same('Add posts the form', ['add', '5000'], [p.last().data.action, p.last().data.vid]);
  p.last().reply(422, {error: 'Fix the values.', errors: {vid: 'Not <b>valid</b>.', vlans: 'Another <b>change</b>.'}});
  await settle();
  same('a refused add keeps the dialog, the text and the reasons',
    [true, '5000', 'Not <b>valid</b>.', 'Another <b>change</b>.', 1],
    [p.shows('#vlanModal'), p.$('#vlan-vid').val(), p.$('#vlanModal .invalid-feedback[data-field="vid"]').text(),
      p.$('#vlan-error').text(), p.loads]);
  p.click('#vlanSave');
  p.rows = rowsOf('add');
  p.pending = true;
  p.last().reply(200, {msg: 'ok'});
  same('a good add asks for the list at once', 2, p.loads);
  await settle();
  same('and shows the row and the line, with no page load', [false, ['1', '4'], NEW, 0],
    [p.shows('#vlanModal'), p.ids(), p.line()[0], p.reloads]);

  // An answer that was asked for before the add says nothing about it.
  p = await open('vlans', {rows: rowsOf('done'), pending: true});
  p.hold = true;
  p.pending = false;
  await p.wait(3);
  p.click('#vlanSave');
  p.last().reply(200, {msg: 'ok'});
  same('an add does not wait for an open poll', 3, p.loads);
  p.held.shift()();
  await p.wait(3);
  same('and one request is open at a time', 3, p.loads);
  p.status = 0;
  p.held.shift()();
  await p.wait(3);
  same('the poll goes on until a new answer says that nothing is open', 4, p.loads);

  // The same for an answer to Refresh that was asked for before the change.
  p = await open('vlans', {rows: rowsOf('add'), pending: true});
  p.hold = true;
  refreshRows(p);
  p.click('#vlanConfirm');
  p.last().reply(200, {msg: 'ok'});
  p.held.shift()();
  await settle(10);
  same('an answer from before a good Confirm does not turn the button on again', [NEW, left(118), false], p.line());

  // An add before the first load has ended.
  p = await open('vlans', {rows: rowsOf('add'), pending: false, hold: true});
  p.click('#vlanSave');
  p.last().reply(200, {msg: 'ok'});
  same('no poll goes out beside the first load', 1, p.loads);
  p.hold = false;
  p.held.shift()();
  await settle();
  same('its rows are there once', ['1', '4'], p.ids());
  await p.wait(3);
  same('and the list is asked for again', [2, ['1', '4']], [p.loads, p.ids()]);

  // ------------------------------------------------------------------- Remove
  p = await open('vlans', {rows: rowsOf('still')});
  await p.tick(1);
  p.click('#vlanRemove');
  await settle();
  const typed = function(text) {
    p.$('#vlan-typed').val(text).trigger('input');
    return !p.$('#vlanRemoveConfirm').prop('disabled');
  };
  same('Remove needs the name of the interface', [true, 'eno1.50', false, false, true],
    [p.shows('#vlanRemoveModal'), p.$('#vlan-remove-name').text(), typed(''), typed('eno1.5'), typed('eno1.50')]);
  p.click('#vlanRemoveConfirm');
  p.last().reply(422, {error: 'no', errors: {vid: 'It has the <b>default</b> route.'}});
  await settle();
  same('a refused removal keeps the dialog and shows the reason', [true, 'eno1.50', 'It has the <b>default</b> route.'],
    [p.shows('#vlanRemoveModal'), p.$('#vlan-typed').val(), p.$('#vlan-remove-error').text()]);
  p.click('#vlanRemoveConfirm');
  p.last().reply(200, {msg: 'ok'});
  same('a good removal asks for the list at once', 2, p.loads);
  await settle();
  same('and closes the dialog, with no page load', [false, 0], [p.shows('#vlanRemoveModal'), p.reloads]);
}

async function dnsNames() {
  same('the list has the added names only', [
    {id: 'netdns-added.example.com', name: 'added.example.com'},
    {id: 'netdns-second.example.com', name: 'second.example.com'}
  ], names.data);
  same('a user with settings.view only gets no name from the list', [true, false],
    [/do not have permission/.test(refused), /added\.example\.com/.test(refused)]);

  // ---------------------------------------------------------------- the page
  let p = await open('names', {rows: names.data});
  const outside = function() {
    return p.$('input:not([type="hidden"])').not('.modal input, .dt-container input').length;
  };
  same('DNS Names: the added names, in <code>', ['added.example.com', 'second.example.com'],
    p.$('#netdnsNamesTable tbody td code').toArray().map(function(code) { return p.$(code).text(); }));
  same('no row has a button, and no field is outside a dialog', [0, 0], [p.$('#netdnsNamesTable button').length, outside()]);
  same('the recent requests are there, escaped', [1, true, 0],
    [p.$('#netdns-requests .alert-info').length, /<b>who<\/b>.*<b>m<\/b>/.test(p.$('#netdns-requests').text()),
      p.$('#netdns-requests b').length]);
  p = await open('names', {html: pages['names view']});
  same('a viewer gets the recent requests, no card and no request for the names', [1, 0, 0, 0],
    [p.$('#netdns-requests #netdnsRequestsTable').length, p.$('#netdnsNamesTable').length, p.$('#netdnsAddModal').length, p.loads]);
  p = await open('names', {html: pages['names external']});
  same('a certificate from outside FOG: the notice, and no table', [1, 0, 0],
    [p.$('.alert-warning').length, p.$('table, button, form').length, p.loads]);
  p = await open('names', {html: pages['names none']});
  same('with no added name the card is there, and the table is empty', [0, ['netdnsAdd']], [p.ids().length, p.on()]);
  p = await open('names', {rows: [{id: 'netdns-x', name: '<b>x</b>'}]});
  same('a tag in a name is text', ['<b>x</b>', 0], [p.cell('netdns-x', 0), p.$('#netdnsNamesTable tbody b').length]);

  // ----------------------------------------------------- the recent requests
  // Waits for a state and not for a time: a slow computer needs longer.
  const until = async function(there) {
    for (let i = 0; i < 300 && !there(); i++) {
      await settle(10);
    }
  };
  const built = function() {
    const list = p.$('#netdnsRequestsTable');
    return !list.length || (p.$.fn.dataTable.isDataTable(list[0]) && list.DataTable().ready());
  };
  p = await open('names', {rows: names.data});
  await until(built);
  // The tables of recent requests, whether it is a DataTable, its search boxes
  // and its rows.
  const recent = function() {
    const list = p.$('#netdns-requests #netdnsRequestsTable');
    return [list.length, p.$.fn.dataTable.isDataTable(list[0]), p.$('#netdns-requests .dt-search input').length,
      list.find('tbody tr').length];
  };
  const load = async function() {
    const answered = new Promise(function(done) { p.api().one('xhr.dt', done); });
    refreshRows(p);
    await answered;
    await until(built);
  };
  same('DNS Names: the recent requests are one table', [1, true, 1, 2], recent());
  const search = function() { return p.$('#netdnsRequestsTable').DataTable().search(); };
  p.$('#netdnsRequestsTable').DataTable().search('added').draw();
  const node = p.$('#netdnsRequestsTable')[0];
  await load();
  await load();
  same('after three loads there is one table, and with the same answer it keeps its search',
    [3, [1, true, 1, 1], 'added', true], [p.loads, recent(), search(), p.$('#netdnsRequestsTable')[0] === node]);
  p.requests = names.requests.replace('added.example.com', 'other.example.com');
  await load();
  same('another answer replaces it', [[1, true, 1, 2], '', true],
    [recent(), search(), /other\.example\.com/.test(p.$('#netdnsRequestsTable').text())]);
  p.requests = '<p>no list</p>';
  await load();
  same('an answer with no list in it, and DataTables does not keep the old one', ['no list', 0],
    [p.$('#netdns-requests').text(), p.$.fn.dataTable.settings.filter(function(one) { return one.sTableId === 'netdnsRequestsTable'; }).length]);
  p.requests = names.requests;
  await load();
  same('and the list comes back, with no error', [[1, true, 1, 2], []], [recent(), p.errors]);

  // The names answer before the saved layout of the recent requests does.
  p = await open('names', {rows: names.data, holdLayout: true});
  p.requests = names.requests.replace('added.example.com', 'newest.example.com');
  await new Promise(function(done) {
    p.api().one('xhr.dt', done);
    refreshRows(p);
  });
  const newest = function() { return /newest/.test(p.$('#netdns-requests').text()); };
  same('while the layout loads the table waits', [1, false], [p.layouts.length, newest()]);
  p.holdLayout = false;
  p.layouts.shift()();
  await until(function() { return newest() && built(); });
  same('then the newest answer is there, once, with no error', [[1, true, 1, 2], true, []],
    [recent(), newest(), p.errors]);

  // ------------------------------------------------------- the ticked names
  p = await open('names', {rows: names.data});
  same('no name ticked', [['netdnsAdd'], 'Select one name'], [p.on(), p.$('#netdnsRemove').attr('title')]);
  await p.tick('netdns-added.example.com');
  same('one name', ['netdnsRemove', 'netdnsAdd'], p.on());
  await p.tick('netdns-second.example.com');
  same('two names', ['netdnsAdd'], p.on());

  // ---------------------------------------------------------------------- Add
  p = await open('names', {rows: names.data});
  // Enter in a field is a click on the submit button of its form.
  const enter = function() {
    Array.from(p.$('#netdns-name')[0].form.elements).filter(function(el) { return el.type === 'submit'; })[0].click();
  };
  p.click('#netdnsAdd');
  await settle();
  p.$('#netdns-name').val('*.example.com');
  enter();
  enter();
  same('Enter sends one post', [1, {action: 'add', name: '*.example.com'}], [p.sent.length, p.last().data]);
  p.last().reply(422, {error: 'x', errors: {name: 'A <b>wildcard</b>.', busy: 'Another change is not finished.'}});
  await settle();
  same('a refused name keeps the dialog and the text, with the reason under the field and the other one in the box',
    [true, '*.example.com', true, 'A <b>wildcard</b>.', 'Another change is not finished.', 1],
    [p.shows('#netdnsAddModal'), p.$('#netdns-name').val(), p.$('#netdns-name').hasClass('is-invalid'),
      p.$('#netdnsAddModal .invalid-feedback').text(), p.$('#netdns-add-error:not(.d-none)').text(), p.loads]);
  p.$('#netdns-name').val('new.example.com');
  p.click('#netdnsAddSend');
  same('the next try takes the old reasons away', [2, false, 0],
    [p.sent.length, p.$('#netdns-name').hasClass('is-invalid'), p.$('#netdns-add-error:not(.d-none)').length]);
  p.requests = '<p id="new-requests">new</p>';
  p.last().reply(200, {msg: 'Requested.'});
  await settle();
  same('a good add closes the dialog and loads the list and the recent requests, not the page', [false, 2, 'new', 0],
    [p.shows('#netdnsAddModal'), p.loads, p.$('#netdns-requests').text(), p.reloads]);
  p.click('#netdnsAdd');
  await settle();
  same('the next Add starts empty', '', p.$('#netdns-name').val());
  p.$('#netdns-name').val('kept.example.com');
  enter();
  p.last().drop();
  await settle();
  same('an add with no answer keeps the dialog, the text and the button', [true, 'kept.example.com', false],
    [p.shows('#netdnsAddModal'), p.$('#netdns-name').val(), p.$('#netdnsAddSend').prop('disabled')]);

  // ------------------------------------------------------------------- Remove
  p = await open('names', {rows: names.data});
  await p.tick('netdns-added.example.com');
  p.click('#netdnsRemove');
  await settle();
  same('Remove asks first, with the name', [0, true, 'added.example.com', true],
    [p.sent.length, p.shows('#netdnsRemoveModal'), p.$('#netdns-remove-name').text(),
      /FOG issues the web certificate again without this name\./.test(p.$('#netdnsRemoveModal').text())]);
  p.click('#netdnsRemoveConfirm');
  p.click('#netdnsRemoveConfirm');
  same('and posts once', [1, {action: 'remove', name: 'added.example.com'}], [p.sent.length, p.last().data]);
  p.last().reply(422, {error: 'x', errors: {name: '<b>No</b>.', busy: 'Wait.'}});
  await settle();
  same('a refused removal keeps the dialog and shows each reason in its box', [true, '<b>No</b>. Wait.'],
    [p.shows('#netdnsRemoveModal'), p.$('#netdns-remove-error').text()]);
  p.click('#netdnsRemoveConfirm');
  p.requests = '<p>gone</p>';
  p.last().reply(200, {msg: 'Requested.'});
  await settle();
  same('a good one closes it and loads the list and the recent requests, not the page', [false, 2, 'gone', 0],
    [p.shows('#netdnsRemoveModal'), p.loads, p.$('#netdns-requests').text(), p.reloads]);
}

vlans().then(dnsNames).then(function() {
  console.log(failures ? failures + ' failed' : 'all passed');
  process.exit(failures ? 1 : 0);
}).catch(function(e) {
  console.log('FAIL: ' + (e && e.stack || e));
  process.exit(1);
});
NODEEOF
