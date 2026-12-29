#!/bin/bash
#
# The DHCP Scopes, Reservations and DNS Records tables in the browser (#4204).
#
# This EXECUTES the three page scripts with the real fog.common.js, jQuery,
# DataTables and Bootstrap on a DOM (jsdom), on the HTML and the rows that
# NetworkManagement makes. Only the server is a stand-in. It checks that:
#  - no row has a button, and the buttons below follow the ticked rows;
#  - Select All never ticks a Primary row, and the page says why (#4298);
#  - addresses and numbers sort by value;
#  - Delete posts one row at a time, a refusal does not stop the next one, and
#    Cancel and a server that does not answer stop the rest;
#  - Enable selected and Disable selected post only for the rows in the other
#    state, and a refused row keeps its tick;
#  - Add and Edit load the rows again and not the page, and a refusal keeps the
#    text in the form;
#  - a name, a message or a host name with a tag is text;
#  - Reserve selected on the DHCP Leases page works with no Reservations table;
#  - Reservations follows the view mode, and its buttons and the search also
#    work for the rows that infinite scroll has not drawn (#4299).
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node, php or jsdom missing the test FAILS if CI is
# set, and prints SKIP otherwise.
#
# Usage: sh tests/network-tables-js.test.sh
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
NET_interface='eth0'
NET_fog_server_ip='192.0.2.10'
NET_subnet_mask='255.255.255.0'
DHCP_enabled='yes'
DHCP_engine='kea'
DHCP_router='192.0.2.1'
DHCP_range_start='192.0.2.100'
DHCP_range_end='192.0.2.200'
DHCP6_range_start='2001:db8:1::100'
DHCP6_range_end='2001:db8:1::200'
EOF

FOG_TEST_ROOT="$ROOT" FOG_TEST_BASE="$WORK" php >"$WORK/pages.json" 2>"$WORK/errors" <<'PHPEOF'
<?php
define('FOG_BASE_DIR', getenv('FOG_TEST_BASE'));
require_once getenv('FOG_TEST_ROOT') . '/tests/lib/fog-test-harness.php';
FogTestHarness::boot('network-tables-js');
$db = FogTestHarness::fakeDb();
$user = (new \FOG\Items\User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_registry', null);

// This computer has one interface.
eval('namespace FOG\Net; function net_get_interfaces() { return ["eth0" => ["up" => true, "unicast" => ['
    . '["address" => "192.0.2.10", "netmask" => "255.255.255.0"]]]]; }');
/** A row of networkScopes. */
$scope = static function (int $id, string $name, array $more): array {
    return $more + [
        'nsID' => $id, 'nsName' => $name, 'nsDescription' => 'About ' . $id, 'nsVLAN' => null, 'nsKind' => 'relay',
        'nsInterface' => '', 'nsNetwork' => null, 'nsPrefix' => null, 'nsRangeStart' => '', 'nsRangeEnd' => '',
        'nsRouter' => '', 'nsDNS' => '', 'nsLeaseTime' => null, 'nsEnabled' => 0, 'nsState' => 'pending',
        'nsMessage' => '', 'nsUpdatedAt' => null, 'nsRegProfileID' => null, 'nsFamily' => 'v4', 'nsBootFiles' => 0,
        'nsStorageGroupID' => null
    ];
};
$scopes = [
    $scope(1, 'Annex', ['nsVLAN' => 1000, 'nsNetwork' => '10.0.0.0', 'nsPrefix' => 24]),
    $scope(2, 'Lab', [
        'nsVLAN' => 9, 'nsNetwork' => '9.0.0.0', 'nsPrefix' => 24, 'nsRouter' => '9.0.0.1',
        'nsRangeStart' => '9.0.0.10', 'nsRangeEnd' => '9.0.0.20', 'nsBootFiles' => 1,
        'nsDNS' => '9.0.0.2', 'nsLeaseTime' => 3600, 'nsRegProfileID' => 7
    ]),
    $scope(3, 'Office', [
        'nsVLAN' => 50, 'nsNetwork' => '100.64.0.0', 'nsPrefix' => 24, 'nsEnabled' => 1, 'nsMessage' => '<b>late</b>',
        'nsRangeStart' => '100.64.0.10', 'nsRangeEnd' => '100.64.0.20', 'nsStorageGroupID' => 3
    ]),
    $scope(4, '<b>Shed</b>', [])
];
/** A row of networkReservations. */
$reservation = static function (int $id, string $address, array $more = []): array {
    return $more + [
        'nrID' => $id, 'nrFamily' => 'v4', 'nrClient' => '02:00:00:00:00:' . sprintf('%02x', $id), 'nrAddress' => $address,
        'nrHostname' => '', 'nrHostID' => 0, 'nrEnabled' => 1, 'nrState' => 'applied', 'nrMessage' => '',
        'nrUpdatedAt' => null, 'hostName' => null
    ];
};
$reservations = [
    $reservation(1, '10.0.0.100', ['nrHostname' => '<b>pc</b>', 'nrMessage' => '<b>m</b>']),
    $reservation(2, '10.0.0.9', ['nrHostname' => 'null', 'nrHostID' => 8, 'hostName' => '<b>eight</b>']),
    $reservation(3, '10.0.0.10', ['nrEnabled' => 0])
];
/** A row of networkDnsRecords. */
$record = static function (int $id, string $type, string $name, string $value, string $value6 = ''): array {
    return [
        'ndrID' => $id, 'ndrType' => $type, 'ndrName' => $name, 'ndrValue' => $value, 'ndrValue6' => $value6,
        'ndrEnabled' => 1, 'ndrState' => 'pending', 'ndrMessage' => '', 'ndrUpdatedAt' => null
    ];
};
$records = [
    $record(1, 'host', 'ten', '10.0.0.10', '2001:db8::1'),
    $record(2, 'host', 'nine', '10.0.0.9'),
    $record(3, 'host', 'six', '', '2001:db8::2'),
    $record(4, 'cname', '<b>www</b>', 'files.example')
];
$db->responder = static function ($sql) use ($scopes, $reservations, $records) {
    if (false !== strpos($sql, 'FROM `networkScopes`')) {
        return $scopes;
    }
    if (false !== strpos($sql, 'FROM `networkScopeNodes`')) {
        return [['nsnScopeID' => 2, 'nsnNodeID' => 4], ['nsnScopeID' => 2, 'nsnNodeID' => 5]];
    }
    if (false !== strpos($sql, 'FROM `networkReservations`')) {
        return $reservations;
    }
    if (false !== strpos($sql, 'FROM `networkDnsRecords`')) {
        return $records;
    }
    return null;
};

$GLOBALS['node'] = 'network';
$GLOBALS['sub'] = 'netscopes';
$page = new \FOG\Pages\NetworkManagement();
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
$all = static function (string $permission) {
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => [$permission]]);
};
$out = ['rows' => []];

// The whole pages, as a user with settings.view only gets them.
$all('settings.view');
$out['view'] = [
    'scopes' => $call('netscopes'),
    'reservations' => $call('netreservations'),
    'dnsRecords' => $call('netdnsrecords')
];
$all('*');
// This computer is no FOG master node, so the page itself draws no buttons
// here. The same parts, with the buttons, in the page's own wrapper.
$wrap = static function (string $html, string $inner): string {
    return str_replace('data-can-edit="0"', 'data-can-edit="1"', substr($html, 0, strpos($html, '>') + 1)) . $inner . '</div>';
};
$scopeModals = $call('_scopeModals', ['NET_interface' => 'no-such-if'], [7 => ['name' => 'p', 'enabled' => true]], [
    4 => ['name' => 'n4', 'group' => 'g', 'address' => '10.0.0.4'],
    5 => ['name' => 'n5', 'group' => 'g', 'address' => '10.0.0.5'],
    6 => ['name' => 'n6', 'group' => 'g', 'address' => '10.0.0.6']
], false, [3 => 'g']);
$out['hints'] = [
    'form' => $call('_primaryRowHint', ['DHCP_enabled' => 'yes', 'DHCP_engine' => 'kea'], true),
    'no form' => $call('_primaryRowHint', ['DHCP_enabled' => 'no'], true),
    'no form plain' => $call('_primaryRowHint', ['DHCP_enabled' => 'no'], false)
];
$modals = $call('_reservationModals', true, true);
$out['edit'] = [
    'scopes' => $wrap(
        $out['view']['scopes'],
        $call('_scopesTable', true, false) . $scopeModals
    ),
    'reservations' => $wrap(
        $out['view']['reservations'],
        $call('_reservationsTable', true, true) . implode('', $modals)
    ),
    'dnsRecords' => $wrap(
        $out['view']['dnsRecords'],
        $call('_dnsRecordsTable', true) . implode('', $call('_dnsRecordModals', true))
    ),
    'leases' => $call('_reservationsWrap', true, $modals['form'])
];
$out['rows'] = [
    'scopes' => $call('_scopeRows'),
    'reservations' => $call('_reservationRows'),
    'dnsRecords' => $call('_dnsRecordRows')
];
// The whole page on a master node, for a user who may edit: the one storage
// node has the address of this computer.
$rowsOnly = $db->responder;
$db->responder = static function ($sql) use ($rowsOnly) {
    if (0 === strpos($sql, 'SELECT `ngmID` FROM `nfsGroupMembers`')) {
        return [['ngmID' => 4]];
    }
    return 0 === strpos($sql, 'SELECT `ngmHostname` FROM `nfsGroupMembers`')
        ? [['ngmHostname' => '192.0.2.10']] : $rowsOnly($sql);
};
$out['master'] = $call('netscopes');
file_put_contents(FOG_BASE_DIR . '/.fognetwork', "DHCP_enabled='no'\n");
$out['master no form'] = $call('netscopes');
$all('settings.view');
$out['master view'] = $call('netscopes');
while (ob_get_level()) {
    ob_end_clean();
}
echo json_encode($out);
PHPEOF

grep -q '"dnsRecords":\[' "$WORK/pages.json" || {
    echo "FAIL: NetworkManagement drew no tables"
    cat "$WORK/errors" "$WORK/pages.json"
    exit 1
}

node - "$ROOT" "$WORK/pages.json" <<'NODEEOF'
const fs = require('fs');
const path = require('path');
const [ROOT, PAGES] = process.argv.slice(2);
const JSDIR = path.join(ROOT, 'packages/web/management/js');

const jsdom = require(ROOT + '/tests/lib/find-jsdom.js')(ROOT);
if (!jsdom) {
  console.log((process.env.CI ? 'FAIL' : 'SKIP') + ': jsdom is not installed');
  process.exit(process.env.CI ? 1 : 0);
}
const pages = JSON.parse(fs.readFileSync(PAGES, 'utf8'));

let failures = 0;
function check(name, cond, got) {
  if (cond) {
    console.log('ok  ' + name);
  } else {
    console.log('FAIL: ' + name + (got === undefined ? '' : ' (got ' + JSON.stringify(got) + ')'));
    failures++;
  }
}
function same(name, want, got) {
  check(name, JSON.stringify(want) === JSON.stringify(got), got);
}
const settle = function(ms) {
  return new Promise(function(done) { setTimeout(done, ms || 40); });
};
const copy = function(value) { return JSON.parse(JSON.stringify(value)); };
const NO_ANSWER = 'The server gave no answer.';
const TABLES = {
  scopes: {table: 'scopesTable', script: 'netscopes'},
  reservations: {table: 'reservationsTable', script: 'netreservations'},
  dnsRecords: {table: 'dnsRecordsTable', script: 'netdnsrecords'}
};

/** One page for one user, with every request that it sends. */
async function open(kind, opts) {
  opts = opts || {};
  const dom = new jsdom.JSDOM('<!doctype html><body><input type="hidden" id="pageLength" value="10">'
    + '<input type="hidden" id="scrollMode" value="' + (opts.mode || 'infinite') + '">' + (opts.html || pages.edit[kind]) + '</body>', {
    runScripts: 'outside-only',
    pretendToBeVisual: true,
    virtualConsole: new jsdom.VirtualConsole(),
    url: 'https://fog.example/fog/management/index.php?node=network&sub=' + TABLES[kind].script
  });
  const win = dom.window;
  win.Pace = {track: function(fn) { fn(); }, ignore: function(fn) { fn(); }};
  const run = function(rel) {
    win.eval(fs.readFileSync(path.join(JSDIR, rel), 'utf8'));
  };
  ['jquery.min.js', 'bootstrap5.bundle.min.js', 'moment.min.js', 'datatables.min.js', 'dataTables.dateTime.min.js',
    'fog/fog.conditional.fields.js', 'fog/fog.common.js'].forEach(run);
  const $ = win.$;
  // rows is what the server has: a test changes it between two requests.
  const page = {win: win, $: $, rows: copy(opts.rows || pages.rows[kind]), sent: [], toasts: [], loads: 0, reloads: 0, measured: 0};
  $.fx.off = true;
  $.reloadKeepingToasts = function() { page.reloads++; };
  const release = win.fogReleaseColWidths;
  win.fogReleaseColWidths = function(node) { page.measured++; release(node); };
  $.notifyFromAPI = function(answer, jqXHR) { page.toasts.push([jqXHR.status, answer && (answer.msg || answer.error)]); };
  $.notify = function(title, text, type) { page.toasts.push([title, text, type]); };
  $.ajaxTransport('+*', function(request) {
    return {
      send: function(headers, complete) {
        const sub = (/[?&]sub=(\w+)/.exec(request.url) || [])[1] || '';
        const reply = function(status, answer) {
          complete(status, 'x', {text: JSON.stringify(answer)}, 'Content-Type: application/json');
        };
        if (sub === 'get' + TABLES[kind].script) {
          page.loads++;
          setTimeout(function() { reply(200, {data: page.rows}); }, 1);
          return;
        }
        if (sub !== TABLES[kind].script) {
          reply(200, {});
          return;
        }
        page.sent.push({
          type: request.type.toUpperCase(),
          data: Object.fromEntries(new URLSearchParams(request.data || '')),
          reply: reply,
          drop: function() { complete(0, 'error', {}, ''); }
        });
      },
      abort: function() {}
    };
  });
  if (opts.before) {
    opts.before(page);
  }
  run('fog/network/fog.network.' + TABLES[kind].script + '.js');
  const table = '#' + TABLES[kind].table;
  page.api = function() { return $(table).DataTable(); };
  page.trs = function() { return $(table + ' tbody tr').toArray(); };
  page.tr = function(id) { return $(table + ' tbody tr#' + id); };
  // The texts of one column, from the top.
  page.column = function(at) {
    return page.trs().map(function(tr) { return $(tr).children().eq(at).text(); });
  };
  page.sort = function(at, dir) {
    page.api().order([at, dir || 'asc']).draw();
    return page.column(at);
  };
  page.last = function() { return page.sent[page.sent.length - 1]; };
  page.posts = function() { return page.sent.map(function(one) { return one.data; }); };
  // A real click: jQuery's trigger() also runs the handlers of a button that is off.
  page.click = function(sel) { $(sel)[0].click(); };
  page.tick = async function() {
    Array.from(arguments).forEach(function(id) { page.tr(id).children().first().trigger('click'); });
    await settle(10);
  };
  page.ticked = function() {
    return page.api().rows({selected: true}).data().toArray().map(function(row) { return row.id; });
  };
  // Which of the buttons are on.
  page.on = function() {
    return $('.btn-actionbox button[id]').toArray().filter(function(b) { return !b.disabled; })
      .map(function(b) { return b.id; });
  };
  page.shows = function(modal) { return $(modal).hasClass('show'); };
  page.items = function(list) {
    return $(list + ' li').toArray().map(function(li) { return $(li).text(); });
  };
  await settle();
  return page;
}

(async function() {
  // -------------------------------------------------- the rows, as they open
  let p = await open('scopes');
  same('Scopes: the Primary rows are first, then the scopes as the server sent them',
    ['scopePrimary', 'scopePrimary6', '1', '2', '3', '4'], p.trs().map(function(tr) { return tr.id; }));
  same('Scopes: a cell for each header', [18, 18],
    [p.$('#scopesTable thead th').length, p.tr('1').children().length]);
  same('Scopes: a tag in a name is text', ['<b>Shed</b>', 0], [p.column(0)[5], p.$('#scopesTable tbody b').length]);
  same('Scopes: an empty value is a dash', ['—', '—', '—'], [p.column(1)[5], p.column(6)[2], p.column(7)[2]]);
  same('Scopes: a scope with no network, and with no storage node', ['No network', 'No storage nodes'],
    [p.column(5)[5], p.column(9)[5]]);
  same('Scopes: State has the link, the site, a dash, and the message as text',
    ['Network → Settings', 'Network → Settings', 'Site only', '—', 'Pending<b>late</b>', 'Site only'], p.column(16));
  same('Scopes: the link goes to the settings', '?node=network&sub=netsettings',
    p.tr('scopePrimary').find('a').attr('href'));
  same('Scopes: the description is no tooltip', undefined, p.tr('1').attr('title'));

  p = await open('reservations');
  same('Reservations: a tag in the host name, the FOG host or the message is text',
    ['<b>pc</b>', '<b>eight</b>', '<b>m</b>', 0],
    [p.column(4)[0], p.column(5)[1], p.column(8)[0], p.$('#reservationsTable tbody b').length]);
  same('Reservations: the MAC is in <code>', '02:00:00:00:00:01', p.tr('1').find('code').text());
  same('Reservations: a disabled row has a dash as State, and an empty message is blank', ['—', ''],
    [p.column(7)[2], p.column(8)[2]]);

  p = await open('dnsRecords');
  same('DNS Records: both addresses, and the name in <code> as text', ['10.0.0.10, 2001:db8::1', '<b>www</b>'],
    [p.column(2)[0], p.tr('4').find('code').text()]);

  for (const kind of Object.keys(TABLES)) {
    p = await open(kind);
    same(kind + ': no row has a button', 0, p.$('#' + TABLES[kind].table + ' button').length);
    same(kind + ': the row of buttons is right after the table', 1,
      p.$('#' + TABLES[kind].table).closest('.dt-container').nextAll('.btn-actionbox').length);
    p = await open(kind, {html: pages.view[kind]});
    same(kind + ': a user who may only view gets the rows, no button row and no tick button', [pages.rows[kind].length, 0, 0],
      [p.trs().length, p.$('.btn-actionbox').length, p.$('.buttons-select-all').length]);
    p.trs().forEach(function(tr) { p.$(tr).children().first().trigger('click'); });
    await settle(10);
    same(kind + ': and a click ticks nothing', 0, p.$('tr.selected').length);
  }

  // ------------------------------------------------ why Primary has no tick
  const FORM = 'The Primary row is the network of this server. You change it on the Settings page, so you cannot select it here.';
  const NO_FORM = 'The Primary row is the network of this server. The installer sets it, so you cannot select it here.';
  p = await open('scopes');
  same('the sentence links the Settings page',
    FORM.replace('Settings page', '<a href="?node=network&amp;sub=netsettings">Settings page</a>'), pages.hints.form);
  same('with no form on that page it names the installer, and has no link', [NO_FORM, NO_FORM], [pages.hints['no form'], pages.hints['no form plain']]);
  same('each Primary row has it as its title, and an added scope has none', [FORM, FORM, undefined, undefined],
    ['scopePrimary', 'scopePrimary6', '1', '4'].map(function(id) { return p.tr(id).attr('title'); }));
  // The page itself.
  const sentences = function(name) {
    return (pages[name].match(/<p>The Primary row.*?<\/p>/g) || []).map(function(text) { return text.slice(3, -4); });
  };
  same('who may edit reads the right one of them, above the table, and once',
    [[pages.hints.form], [NO_FORM], [], true],
    [sentences('master'), sentences('master no form'), sentences('master view'),
      pages.master.indexOf('<p>The Primary row') < pages.master.indexOf('id="scopesTable"')]);
  p = await open('scopes', {html: pages.master});
  same('and the titles are there', FORM, p.tr('scopePrimary').attr('title'));
  await p.tick('scopePrimary', 1);
  same('an added scope can be selected', [1], p.ticked());
  p.click('.buttons-select-none');
  p.api().ajax.reload(null, false);
  await settle();
  same('the title is there after a new load too', FORM, p.tr('scopePrimary').attr('title'));
  p = await open('scopes', {html: pages.view.scopes});
  same('a user who may only view gets no sentence and no title', [0, undefined],
    [/The Primary row/.test(p.$('#scopes').text()) ? 1 : 0, p.tr('scopePrimary').attr('title')]);

  // ------------------------------------------------------- sorting by value
  p = await open('reservations');
  same('10.0.0.9 is before 10.0.0.10 and 10.0.0.100', ['10.0.0.9', '10.0.0.10', '10.0.0.100'], p.sort(2));
  p = await open('dnsRecords');
  same('DNS Records: IPv4 by value, then IPv6, then a name',
    ['10.0.0.9', '10.0.0.10, 2001:db8::1', '2001:db8::2', 'files.example'], p.sort(2));
  p = await open('scopes');
  same('Subnet: 9.0.0.0/24 is before 10.0.0.0/24, and no network is first',
    ['No network', '9.0.0.0/24', '10.0.0.0/24', '100.64.0.0/24'],
    p.sort(5).filter(function(text) { return !/^192|^2001|^—/.test(text); }));
  same('Range: by its start', ['9.0.0.10 - 9.0.0.20', '100.64.0.10 - 100.64.0.20', '192.0.2.100 - 192.0.2.200',
    '2001:db8:1::100 - 2001:db8:1::200'], p.sort(6).slice(-4));
  same('VLAN: 9, 50, 1000 after the dashes', ['—', '—', '—', '9', '50', '1000'], p.sort(1));
  same('and down', ['1000', '50', '9'], p.sort(1, 'desc').slice(0, 3));
  p = await open('scopes', {before: function(page) {
    ['hosts', 'leases', 'pool', 'tasks'].forEach(function(key) {
      Object.assign(page.rows[2], {[key]: '1,000', [key + 'Sort']: 1000});
      Object.assign(page.rows[3], {[key]: '9 of 10 (90%)', [key + 'Sort']: 9});
      Object.assign(page.rows[4], {[key]: '50', [key + 'Sort']: 50});
    });
  }});
  [12, 13, 14, 15].forEach(function(at) {
    same('count column ' + at + ' sorts by the number', ['9 of 10 (90%)', '50', '1,000'], p.sort(at).slice(-3));
  });

  // -------------------------------------------- the buttons and the ticked rows
  p = await open('scopes');
  same('nothing ticked: only Add is on', ['scopeAdd'], p.on());
  same('the hints', ['Select one or more rows first', 'Select one row', 'Select one or more disabled rows', 'Select one or more enabled rows'],
    ['Delete', 'Edit', 'Enable', 'Disable'].map(function(name) { return p.$('#scope' + name).attr('title'); }));
  await p.tick(1);
  same('one disabled row', ['scopeDelete', 'scopeEdit', 'scopeEnable', 'scopeAdd'], p.on());
  await p.tick(2);
  same('two disabled rows', ['scopeDelete', 'scopeEnable', 'scopeAdd'], p.on());
  await p.tick(3);
  same('rows in both states', ['scopeDelete', 'scopeEnable', 'scopeDisable', 'scopeAdd'], p.on());
  await p.tick(1, 2);
  same('one enabled row', ['scopeDelete', 'scopeEdit', 'scopeDisable', 'scopeAdd'], p.on());
  await p.tick('scopePrimary');
  same('a click on a Primary row ticks nothing', [3], p.ticked());
  p.click('.buttons-select-all');
  await settle();
  same('Select All leaves out the Primary rows', [1, 2, 3, 4], p.ticked());
  same('also on the screen', 0, p.$('#scopePrimary.selected, #scopePrimary6.selected').length);
  p.click('.buttons-select-none');
  await settle();
  same('and Deselect All turns the buttons off', ['scopeAdd'], p.on());

  // ------------------------------------------------------------------- Delete
  p = await open('scopes');
  await p.tick(1, 2, 4);
  p.click('#scopeDelete');
  await settle();
  same('the dialog has the names of the ticked rows, as text', ['Annex', 'Lab', '<b>Shed</b>'], p.items('#scopeDeleteList'));
  p.click('#scopeDeleteConfirm');
  p.click('#scopeDeleteConfirm');
  same('one request at a time', [{action: 'delete', id: '1'}], p.posts());
  check('Delete selected is off meanwhile', p.$('#scopeDelete').prop('disabled'));
  p.last().reply(404, {error: 'This scope does not exist.'});
  same('a refusal does not stop the next one', {action: 'delete', id: '2'}, p.last().data);
  p.rows = p.rows.filter(function(row) { return row.id !== 2 && row.id !== 4; });
  p.last().reply(200, {msg: 'ok'});
  same('a deleted row leaves the list', ['Annex: This scope does not exist.', '<b>Shed</b>'], p.items('#scopeDeleteList'));
  p.last().reply(200, {msg: 'ok'});
  await settle();
  same('the refused row stays with its reason, and the dialog stays open', [['Annex: This scope does not exist.'], true],
    [p.items('#scopeDeleteList'), p.shows('#scopeDeleteModal')]);
  same('the table loads again, and the page does not', [2, 0], [p.loads, p.reloads]);
  same('with the rows of now', ['scopePrimary', 'scopePrimary6', '1', '3'], p.trs().map(function(tr) { return tr.id; }));
  p.click('#scopeDeleteConfirm');
  same('Delete asks again for the refused row only', [4, {action: 'delete', id: '1'}], [p.sent.length, p.last().data]);
  p.last().reply(200, {msg: 'ok'});
  await settle();
  same('with no refusal the dialog closes and the table loads again', [false, 3, 0],
    [p.shows('#scopeDeleteModal'), p.loads, p.reloads]);

  // Cancel in the middle.
  p = await open('dnsRecords');
  await p.tick(1, 2, 3);
  p.click('#dnsRecordDelete');
  await settle();
  p.click('#dnsRecordDeleteConfirm');
  p.click('#dnsRecordDeleteCancel');
  await settle();
  check('Cancel closes the dialog', !p.shows('#dnsRecordDeleteModal'));
  p.click('#dnsRecordDelete');
  p.$('#dnsRecordDelete').prop('disabled', false).trigger('click');
  await settle();
  check('Delete selected does nothing while the last request is open', !p.shows('#dnsRecordDeleteModal'));
  same('and the table waits for it', [1, 1], [p.sent.length, p.loads]);
  p.rows.shift();
  p.last().reply(200, {msg: 'ok'});
  await settle();
  same('no more posts go out, and the table loads again', [1, 2], [p.sent.length, p.loads]);
  same('the rows that were not sent keep their tick', [2, 3], p.ticked());
  p.click('#dnsRecordDelete');
  await settle();
  same('then Delete selected works again', [true, ['nine', 'six']], [p.shows('#dnsRecordDeleteModal'), p.items('#dnsRecordDeleteList')]);

  // No answer: status 0.
  p = await open('reservations');
  await p.tick(1, 2, 3);
  p.click('#reservationDelete');
  await settle();
  p.click('#reservationDeleteConfirm');
  p.last().reply(200, {msg: 'ok'});
  p.last().drop();
  await settle();
  same('after no answer nothing more goes out', 2, p.sent.length);
  same('and each row that is left says so', ['10.0.0.9: ' + NO_ANSWER, '10.0.0.10: ' + NO_ANSWER], p.items('#reservationDeleteList'));
  same('the dialog stays, and the table loads again', [true, 2], [p.shows('#reservationDeleteModal'), p.loads]);
  p.click('#reservationDeleteConfirm');
  p.last().reply(500, null);
  p.last().reply(409, {error: '<i>No</i>'});
  await settle();
  same('an answer with no reason does not stop the next, and a reason is text',
    [4, ['10.0.0.9: ' + NO_ANSWER, '10.0.0.10: <i>No</i>']], [p.sent.length, p.items('#reservationDeleteList')]);

  // $.postInTurn() by itself.
  const calls = [];
  const turn = p.$.postInTurn('?sub=netreservations', ['a', 'b', 'c'], function(row) { return {id: row}; },
    function(row, reason) { calls.push([row, reason]); }, function(refused) { calls.push(['done', refused]); });
  p.last().reply(400, {error: 'no'});
  turn.stop();
  p.last().reply(400, {});
  same('stop(): the open request ends, done() runs once, and the row that was not sent is left out',
    [['a', 'no'], ['b', null], ['done', [{row: 'a', reason: 'no'}, {row: 'b', reason: null}]]], calls);

  // --------------------------------------------------------- Enable and Disable
  p = await open('scopes');
  await p.tick(1, 2, 3);
  p.click('#scopeEnable');
  same('Enable selected asks nothing, and starts with the first disabled row', {action: 'toggle', id: '1', enabled: '1'}, p.last().data);
  same('its buttons are off while it runs', [true, true], [p.$('#scopeEnable').prop('disabled'), p.$('#scopeDisable').prop('disabled')]);
  p.last().reply(422, {error: 'Add an address range before you enable this scope.'});
  p.rows[3].enabled = true;
  p.rows[3].state = 'Pending';
  p.last().reply(200, {msg: 'The scope was enabled.'});
  await settle();
  same('an enabled row gets no post', ['1', '2'], p.posts().map(function(data) { return data.id; }));
  same('each answer shows as a message', [[422, 'Add an address range before you enable this scope.'], [200, 'The scope was enabled.']], p.toasts);
  same('the refused row keeps its tick, the others lose it', [1], p.ticked());
  same('the table loads again, with the new state', [2, 0, 'Pending'], [p.loads, p.reloads, p.tr('2').children().eq(16).text()]);
  same('and the buttons follow the row that is ticked', ['scopeDelete', 'scopeEdit', 'scopeEnable', 'scopeAdd'], p.on());
  p.click('.buttons-select-none');
  await p.tick(2, 3);
  p.click('#scopeDisable');
  p.last().drop();
  await settle();
  same('Disable selected posts enabled=0, and stops when there is no answer', [3, {action: 'toggle', id: '2', enabled: '0'}],
    [p.sent.length, p.last().data]);
  same('a message names the rows with no answer', ['Lab, Office', NO_ANSWER, 'error'], p.toasts[p.toasts.length - 1]);
  same('and they keep their tick', [2, 3], p.ticked());
  p.rows[3].enabled = p.rows[4].enabled = false;
  p.api().ajax.reload(null, false);
  await settle();
  same('a load that brings the ticked rows in another state turns the buttons', ['scopeDelete', 'scopeEnable', 'scopeAdd'], p.on());

  // -------------------------------------------------------------- Add and Edit
  // The page bar, the length menu and the scroll box.
  const bars = function(page) {
    return ['.dt-paging', '.dt-length', '.dt-scroll-body'].map(function(sel) { return page.$(sel).length; });
  };
  const many = [];
  for (let i = 1; i <= 25; i++) {
    many.push(Object.assign({}, pages.rows.reservations[0], {id: i, name: '10.0.0.' + i, address: '10.0.0.' + i}));
  }
  p = await open('reservations', {rows: many, mode: 'paged'});
  same('with the view mode "paged" Reservations has pages', [1, 1, 0], bars(p));
  p.api().search('10.0.0.').page(1).draw('page');
  same('a page of rows at a time', [10, '11'], [p.trs().length, p.trs()[0].id]);
  p.click('#reservationAdd');
  await settle();
  p.$('#reservation-client').val('02:00:00:00:00:99');
  p.$('#reservation-address').val('10.0.0.999');
  p.click('#reservationSave');
  same('Add posts the form', ['add', '02:00:00:00:00:99', '10.0.0.999'],
    [p.last().data.action, p.last().data.client, p.last().data.address]);
  p.last().reply(422, {error: 'Check the form.', errors: {address: 'Not an <b>address</b>.'}});
  await settle();
  same('a refused add keeps the dialog, the text and the reason under the field',
    [true, '10.0.0.999', 'Not an <b>address</b>.', 1, 0],
    [p.shows('#reservationModal'), p.$('#reservation-address').val(),
      p.$('#reservationModal .invalid-feedback[data-field="address"]').text(), p.loads, p.reloads]);
  p.click('#reservationSave');
  p.last().reply(200, {msg: 'ok'});
  await settle();
  same('a new reservation closes the dialog and loads the rows, not the page', [false, 2, 0],
    [p.shows('#reservationModal'), p.loads, p.reloads]);
  same('Reservations: the columns are measured again', 1, p.measured);
  same('the search text and the page stay', ['10.0.0.', 1, '11'], [p.api().search(), p.api().page(), p.trs()[0].id]);

  // ----------------------- Reservations with more rows than fit in the view
  const lots = [];
  for (let i = 1; i <= 300; i++) {
    lots.push(Object.assign({}, pages.rows.reservations[0], {id: i, name: 'n' + i, address: '10.0.1.' + i,
      hostname: 'pc' + i, message: 'A long message. '.repeat(20), enabled: i !== 300,
      edit: Object.assign({}, pages.rows.reservations[0].edit, {id: i, hostname: 'pc' + i})}));
  }
  // jsdom has no layout, and Scroller needs the height of a row.
  const tall = function(page) {
    const height = page.$.fn.outerHeight;
    page.$.fn.outerHeight = function() { return this.is('tr') ? 33 : height.apply(this, arguments); };
  };
  p = await open('reservations', {rows: lots, before: tall});
  same('with "infinite" Reservations has no page bar and no length menu', [0, 0, 1], bars(p));
  const drawn = p.trs().length;
  check('and draws only a part of the rows', drawn > 10 && drawn < 200, drawn);
  same('a long message is cut to one line, and does not widen the list', [true, '30rem'],
    [p.$('#reservationsTable').hasClass('fog-table-clip'), p.tr(1).children().last()[0].style.maxWidth]);
  p.click('.buttons-select-all');
  await settle();
  same('Select All takes all of them', 300, p.ticked().length);
  same('and the row that is not drawn turns Enable on', [0, true], [p.tr(300).length, p.on().indexOf('reservationEnable') >= 0]);
  p.click('#reservationEnable');
  same('Enable selected posts for that row only', [{action: 'toggle', id: '300', enabled: '1'}], p.posts());
  p.rows[299].enabled = true;
  p.last().reply(200, {msg: 'ok'});
  await settle();
  same('and the table loads again', [1, 2, []], [p.sent.length, p.loads, p.ticked()]);
  p.api().search('pc29').draw();
  same('the search finds rows that were not drawn', [11, 'pc29', 'pc299'],
    [p.trs().length, p.column(4)[0], p.column(4)[10]]);
  await p.tick(299);
  p.click('#reservationEdit');
  await settle();
  same('Edit selected takes the ticked row', ['299', 'pc299'], ['id', 'hostname'].map(function(field) { return p.$('#reservation-' + field).val(); }));
  const scrollBox = p.$('.dt-scroll-body')[0];
  scrollBox.scrollTop = 120;
  p.click('#reservationSave');
  p.last().reply(200, {msg: 'ok'});
  await settle();
  same('after a save the search, the tick and the place in the list stay', [3, 'pc29', [299], 120],
    [p.loads, p.api().search(), p.ticked(), scrollBox.scrollTop]);
  p.click('#reservationDelete');
  await settle();
  same('Delete selected names the ticked row', ['n299'], p.items('#reservationDeleteList'));
  p.click('#reservationDeleteConfirm');
  same('and posts it', {action: 'delete', id: '299'}, p.last().data);
  p.rows.splice(298, 1);
  p.last().reply(200, {msg: 'ok'});
  await settle();
  same('and the row is gone', [10, 0], [p.trs().length, p.tr(299).length]);

  p = await open('reservations');
  await p.tick(2);
  p.click('#reservationEdit');
  await settle();
  same('Edit selected fills the form, also with the host name null', ['edit', '2', 'v4', '02:00:00:00:00:02', '10.0.0.9', 'null'],
    ['action', 'id', 'family', 'client', 'address', 'hostname'].map(function(field) { return p.$('#reservation-' + field).val(); }));
  p.click('#reservationSave');
  p.last().reply(200, {msg: 'ok'});
  await settle();
  same('and loads the rows, not the page', [false, 2, 0], [p.shows('#reservationModal'), p.loads, p.reloads]);

  p = await open('scopes');
  await p.tick(2);
  p.click('#scopeEdit');
  await settle();
  same('Scopes: Edit selected fills the form',
    ['2', 'Lab', 'About 2', '9', '9.0.0.0', '24', '9.0.0.10', '9.0.0.20', '9.0.0.1', '9.0.0.2', '3600', '7', ['4', '5'], '', true],
    ['id', 'name', 'description', 'vlan', 'network', 'prefix', 'rangeStart', 'rangeEnd', 'router', 'dns', 'leaseTime',
      'regProfileID', 'storageNodeIDs', 'storageGroupID'].map(function(field) { return p.$('#scope-' + field).val(); })
      .concat(p.$('#scope-bootFiles').prop('checked')));
  p.click('#scopeSave');
  p.last().reply(200, {msg: 'ok'});
  await settle();
  same('Scopes: and loads the rows, not the page', [false, 2, 0], [p.shows('#scopeModal'), p.loads, p.reloads]);
  same('Scopes: the columns are measured again', 1, p.measured);
  p.click('.buttons-select-none');
  await p.tick(3);
  p.click('#scopeEdit');
  await settle();
  same('Scopes: the next Edit takes the values of its own row', ['3', 'Office', '3', [], false],
    ['id', 'name', 'storageGroupID', 'storageNodeIDs'].map(function(field) { return p.$('#scope-' + field).val(); })
      .concat(p.$('#scope-bootFiles').prop('checked')));

  p = await open('dnsRecords');
  await p.tick(1);
  p.click('#dnsRecordEdit');
  await settle();
  same('DNS Records: Edit selected fills the form', ['1', 'host', 'ten', '10.0.0.10', '2001:db8::1'],
    ['id', 'type', 'name', 'value', 'value6'].map(function(field) { return p.$('#dnsrecord-' + field).val(); }));
  p.click('#dnsRecordSave');
  p.last().reply(200, {msg: 'ok'});
  await settle();
  same('DNS Records: and loads the rows, not the page', [false, 2, 0], [p.shows('#dnsRecordModal'), p.loads, p.reloads]);
  same('DNS Records: the columns are measured again', 1, p.measured);

  // --------------------------------------------------------- Reserve a group
  p = await open('reservations');
  p.click('#reservationGroup');
  await settle();
  p.$('#reservation-group').append('<option value="5">g</option>').val('5').trigger('change');
  p.last().reply(200, {rows: [{verdict: 'add', host: 'h', mac: 'm', lease: 'l', address: 'a', hostname: 'n', message: ''}]});
  p.click('#reservationGroupAdd');
  same('Reserve a group commits', 'groupadd', p.last().data.action);
  p.last().reply(200, {msg: 'ok'});
  await settle();
  same('and then loads the rows, not the page', [false, 2, 0], [p.shows('#reservationGroupModal'), p.loads, p.reloads]);

  // --------------------------------------------------------- DHCP Leases
  p = await open('reservations', {
    html: '<table id="dataTable"><thead><tr><th>Address</th></tr></thead></table><button id="leaseReserve"></button>' + pages.edit.leases,
    before: function(page) {
      page.$('#dataTable').DataTable({
        select: true,
        columns: [{data: 'address'}],
        data: [{address: '10.0.0.7', familyCode: 'v4', reserveClient: '02:00:00:00:00:07', reserveAddress: '', hostID: 0, hostname: 'seven'}]
      }).row(0).select();
    }
  });
  same('DHCP Leases: the script makes no table', 0, p.loads);
  p.click('#leaseReserve');
  await settle();
  same('Reserve selected fills the form', ['02:00:00:00:00:07', '10.0.0.7', 'seven'],
    ['client', 'address', 'hostname'].map(function(field) { return p.$('#reservation-' + field).val(); }));
  p.click('#reservationSave');
  p.last().reply(200, {msg: 'ok'});
  await settle();
  same('and the page loads again after a save', [0, 1], [p.loads, p.reloads]);

  console.log(failures ? failures + ' failed' : 'all passed');
  process.exit(failures ? 1 : 0);
}()).catch(function(e) {
  console.log('FAIL: ' + (e && e.stack || e));
  process.exit(1);
});
NODEEOF
