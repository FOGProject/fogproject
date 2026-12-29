#!/bin/bash
#
# A list whose rows the server prints is a standard table (#4298).
#
# This EXECUTES the real fog.common.js with jQuery and DataTables on a DOM
# (jsdom), on the HTML that FOGPageRender::listTable() and the Network pages
# make. Only the store of the saved layouts is a stand-in. It checks that:
#  - reinitialize() starts each list, with search and sort, no page bar and no
#    "entries per page", and with the rows in the order of the server;
#  - dates, speeds, ports and addresses sort by value and stay on the left,
#    also when the first row is empty;
#  - a search finds the text of a cell and not its tags;
#  - a list in a part of the page that was replaced starts again, once;
#  - after a drag of a column the saved sort and the saved widths are on the
#    same column;
#  - two lists in two cards both keep the start height;
#  - each list of the Network pages has its ID and all its columns.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node, php or jsdom missing the test FAILS if CI is
# set, and prints SKIP otherwise.
#
# Usage: sh tests/server-list-tables.test.sh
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

cat >"$WORK/.fognetwork" <<'NETEOF'
NET_interface='eth0'
NET_fog_server_ip='192.0.2.10'
DHCP_enabled='yes'
DHCP_engine='kea'
NETEOF

FOG_TEST_ROOT="$ROOT" FOG_TEST_BASE="$WORK" php >"$WORK/pages.json" 2>"$WORK/errors" <<'PHPEOF'
<?php
define('FOG_BASE_DIR', getenv('FOG_TEST_BASE'));
require_once getenv('FOG_TEST_ROOT') . '/tests/lib/fog-test-harness.php';
FogTestHarness::boot('server-list-tables');
$db = FogTestHarness::fakeDb();
$user = (new \FOG\Items\User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic('Authorization', '_permCache', [3 => ['settings.view']]);

$db->responder = static function ($sql) {
    $times = ['2026-02-01 10:00:00', '2025-12-31 09:00:00'];
    if (false !== strpos($sql, "'pending','applying'")) {
        return [];
    }
    if (false !== strpos($sql, 'FROM `networkNameRequests`')) {
        return array_map(static function ($at) {
            return [
                'nnrID' => 1, 'nnrAction' => 'add', 'nnrName' => '<b>n</b>', 'nnrRequestedBy' => 3, 'uName' => 'who',
                'nnrRequestedAt' => $at, 'nnrState' => 'pending', 'nnrMessage' => '<b>m</b>', 'nnrDoneAt' => null
            ];
        }, $times);
    }
    if (false !== strpos($sql, 'FROM `networkSettingsRequests`')) {
        return array_map(static function ($at) {
            return [
                'nsrID' => 1, 'nsrPayload' => '{}', 'nsrRequestedBy' => 3, 'uName' => 'who',
                'nsrRequestedAt' => $at, 'nsrState' => 'applied', 'nsrMessage' => '<b>m</b>', 'nsrDoneAt' => $at
            ];
        }, $times);
    }
    return null;
};

// Three interfaces: the first one has no speed, and the last one no address.
eval('namespace FOG\Net; function net_get_interfaces() {
    $up = static function (...$addresses) {
        return ["up" => true, "unicast" => array_map(static function ($address) {
            return ["address" => $address, "netmask" => "255.255.255.0"];
        }, $addresses)];
    };
    return ["eth0" => $up("192.0.2.10", "192.0.2.11"), "eth1" => $up("9.0.0.1"), "eth2" => $up()];
}');
$GLOBALS['node'] = 'network';
$GLOBALS['sub'] = 'netservices';
$page = new \FOG\Pages\NetworkManagement();
$call = static function (string $method, ...$arguments) use ($page) {
    $method = new \ReflectionMethod($page, $method);
    if (PHP_VERSION_ID < 80100) {
        $method->setAccessible(true);
    }
    ob_start();
    $answer = $method->invoke($page, ...$arguments);
    return ob_get_clean() . $answer;
};
/** One row of the fixture list, with the cells that the pages make. */
$row = static function (string $date, int $speed, array $addresses, string $note, int $leases) use ($call): string {
    return '<tr>' . $call('_orderedCell', '' === $date ? '&mdash;' : 'on ' . substr($date, 8, 2), $date)
        . $call('_orderedCell', $speed < 0 ? 'Unknown' : $speed . ' Mb/s', $speed)
        . $call('_addressesCell', $addresses)
        . '<td>' . \Initiator::e($note) . '</td>'
        . $call('_orderedCell', $leases . '<br><small>Newest: now</small>', $leases) . '</tr>';
};
$rows = $row('', -1, ['10.0.0.10/24', '10.0.9.9/24'], '<b>pc</b>', 9)
    . $row('2026-02-01 10:00:00', 1000, ['9.0.0.1/24'], 'two', 50)
    . $row('2025-12-31 09:00:00', 25000, ['10.0.0.9/24'], 'three', 1000)
    . $row('2026-01-15 08:00:00', 100, [], 'four', 0);
$scope = static function (int $id, string $name, string $router): array {
    return [
        'id' => $id, 'name' => $name, 'description' => '', 'vlan' => null, 'kind' => 'relay', 'interface' => '',
        'network' => '192.168.50.0', 'prefix' => 24, 'rangeStart' => '192.168.50.10', 'rangeEnd' => '192.168.50.20',
        'router' => $router, 'dns' => '', 'leaseTime' => null, 'enabled' => true, 'state' => 'failed',
        'message' => '<b>bad</b>', 'updatedAt' => null, 'regProfileID' => null
    ];
};
$relay = static function (array $scopes) use ($call): string {
    return $call('_relayView', [
        'scopes' => $scopes, 'leases' => [['family' => 'v4', 'address' => '192.168.50.20', 'seen' => '2026-12-01 10:00:00']],
        'routes' => '', 'listening' => true, 'ifaceUp' => [], 'config' => ['DHCP_enabled' => 'yes']
    ]);
};
$one = static function (string $id, string $rows): string {
    return '<div class="card">'
        . \FOG\Base\FOGPage::listTable($id, ['Date', 'Speed', 'Address', 'Note <b>x</b>', 'Leases'], $rows) . '</div>';
};
$out = [
    'markup' => \FOG\Base\FOGPage::listTable('x"y', ['<b>&'], '<tr><td>1</td></tr>'),
    'lists' => $one('one', $rows) . $one('two', $row('', 1, ['14.0.0.1/8'], '', 1) . $row('', 1, ['9.0.0.1/8'], '', 1)),
    'empty' => $one('none', ''),
    'services' => $call('netservices'),
    'pxe' => $call('netpxe'),
    'dns' => $call('_dnsRequestsView'),
    'settings' => $call('_netSettingsView', ['DHCP_enabled' => 'yes', 'DHCP_engine' => 'kea'], [], [], ''),
    'relay' => $relay([$scope(1, 'A', '10.0.0.1'), $scope(2, 'B', ''), $scope(3, 'C', '9.0.0.1')]),
    'relay none' => $relay([])
];
while (ob_get_level()) {
    ob_end_clean();
}
echo json_encode($out);
PHPEOF

grep -q '"relay none":' "$WORK/pages.json" || {
    echo "FAIL: the lists were not drawn"
    cat "$WORK/errors" "$WORK/pages.json"
    exit 1
}

cd "$ROOT" || exit 1
node - "$WORK/pages.json" <<'NODEEOF'
const { open, check, settle, finish } = require('./tests/lib/fog-page.js');
const pages = JSON.parse(require('fs').readFileSync(process.argv[2], 'utf8'));

/** A page that arrives as doPageLoad() brings it. store holds the layouts. */
const load = async (html, options = {}) => {
  const win = open('<input type="hidden" id="pageLength" value="2">'
    + '<input type="hidden" id="scrollMode" value="' + (options.mode || '') + '"><div id="ajaxPageWrapper"></div>', { tables: true });
  const p = { win, $: win.$, store: options.store || {}, errors: [] };
  win.addEventListener('error', (e) => { p.errors.push(e.message); });
  win.fogPrefStore = (key, value) => { p.store[key] = value; };
  // Later, as a request answers: a table is built only then.
  win.fogPrefFetch = (key, done) => { win.setTimeout(() => done(null, p.store[key] || ''), 1); };
  p.$('#ajaxPageWrapper').html(html);
  win.reinitialize();
  await settle(win);
  p.api = (id) => p.$('#' + id).DataTable();
  p.trs = (id) => p.$('#' + id + ' tbody tr').toArray();
  p.column = (id, at) => p.trs(id).map((tr) => p.$(tr).children().eq(at).text());
  p.sort = (id, at, dir) => {
    p.api(id).order([at, dir || 'asc']).draw();
    return p.column(id, at);
  };
  // The number of rows that a search finds.
  p.find = (id, text) => {
    const found = p.api(id).search(text).draw().rows({ search: 'applied' }).count();
    p.api(id).search('').draw();
    return found;
  };
  p.head = (id) => p.$(p.api(id).table().header());
  p.heads = (id) => p.head(id).find('.dt-column-title').toArray().map((th) => p.$(th).text());
  // The heading that is sorted, and how.
  p.sorted = (id) => {
    const th = p.head(id).find('.dt-ordering-asc, .dt-ordering-desc');
    return [th.find('.dt-column-title').text(), th.hasClass('dt-ordering-desc') ? 'desc' : 'asc'];
  };
  p.box = (id) => p.$('#' + id).closest('.dt-container');
  p.isList = (id) => p.$('#' + id).length === 1 && p.$.fn.dataTable.isDataTable('#' + id);
  return p;
};

(async () => {
  check('the markup of a list, with an escaped ID and heading',
    '<table id="x&quot;y" class="display table table-bordered table-striped" data-fog-list>'
    + '<thead><tr><th>&lt;b&gt;&amp;</th></tr></thead><tbody><tr><td>1</td></tr></tbody></table>', pages.markup);

  // --------------------------------------------------------------- the start
  let p = await load(pages.lists);
  check('both lists are tables', [true, true], ['one', 'two'].map(p.isList));
  if (!p.isList('one')) {
    finish();
  }
  check('a heading is text', ['Date', 'Speed', 'Address', 'Note <b>x</b>', 'Leases'], p.heads('one'));
  check('one scroll box, a search, the column menu, no page bar, no length menu, all rows', [1, 1, 1, 0, 0, 4],
    ['.dt-scroll-body', '.dt-search input', '.buttons-colvis', '.dt-paging', '.dt-length']
      .map((sel) => p.box('one').find(sel).length).concat(p.trs('one').length));
  check('the rows are in the order of the server', ['<b>pc</b>', 'two', 'three', 'four'], p.column('one', 3));
  check('nothing can be selected', [0, false], [p.box('one').find('.buttons-select-all').length, p.api('one').init().select]);
  p.win.fogStartLists();
  check('a list starts once', [2, 1], [p.$('.dt-container').length, p.box('one').find('.dt-search').length]);

  // ------------------------------------------------------------- the columns
  check('dates by value, the empty one first', ['—', 'on 31', 'on 15', 'on 01'], p.sort('one', 0));
  check('and down', ['on 01', 'on 15', 'on 31', '—'], p.sort('one', 0, 'desc'));
  check('speed by value, unknown first', ['Unknown', '100 Mb/s', '1000 Mb/s', '25000 Mb/s'], p.sort('one', 1));
  check('addresses by value: none, 9.0.0.1, 10.0.0.9, 10.0.0.10',
    ['—', '9.0.0.1/24', '10.0.0.9/24', '10.0.0.10/2410.0.9.9/24'], p.sort('one', 2));
  check('9.0.0.1 is before 14.0.0.1, whose key reads as a number', ['9.0.0.1/8', '14.0.0.1/8'], p.sort('two', 2));
  check('a count by value', ['0', '9', '50', '1000'], p.sort('one', 4).map((text) => text.replace('Newest: now', '')));
  check('the cells of a date and of the speed stay on the left', [4, 4],
    [0, 1].map((at) => p.trs('one').filter((tr) => tr.children[at].classList.contains('text-start')).length));
  check('a tag in a cell is text', ['<b>pc</b>', 0], [p.sort('one', 3)[0], p.$('#one tbody b').length]);
  check('a search does not find a tag', [0, 0], ['small', 'br'].map((text) => p.find('one', text)));
  check('it finds the text of each cell', [4, 1, 1, 1], ['Newest', '10.0.9.9', '25000', '<b>pc'].map((text) => p.find('one', text)));

  // DataTables reads a text with an "&" as HTML.
  p.$('#ajaxPageWrapper').html('<table id="amp" data-fog-list><thead><tr><th>A</th></tr></thead><tbody>'
    + '<tr><td data-order="1" data-search="&lt;img src=x&gt; &amp; more">1</td></tr></tbody></table>');
  p.win.fogStartLists(p.$('#ajaxPageWrapper'));
  await settle(p.win);
  check('the text for the search is no HTML', [1, 1], ['<img src=x>', '& more'].map((text) => p.find('amp', text)));

  // --------------------------------------------------------- a replaced part
  p = await load('<div id="part">' + pages.lists + '</div><div>' + pages.empty + '</div>');
  check('a list with no rows', 'No data available in table', p.$('#none tbody').text());
  p.api('one').search('two').draw();
  p.api('one').destroy();
  p.api('two').destroy();
  p.$('#part').html(pages.lists);
  p.win.fogStartLists(p.$('#part'));
  await settle(p.win);
  check('the lists of a replaced part start again', [true, true, 3, 4, ''],
    [p.isList('one'), p.isList('two'), p.$('.dt-container').length, p.trs('one').length, p.api('one').search()]);
  check('with no error', [], p.errors);

  // --------------------------------------------------------- a saved layout
  p = await load(pages.lists);
  p.api('one').colReorder.move(0, 4);
  // A person sorts with two clicks on the heading.
  for (let i = 0; i < 2; i++) {
    p.head('one').find('.dt-column-title').eq(0).trigger('click');
    await settle(p.win);
  }
  const wanted = [p.heads('one'), p.sorted('one'), p.column('one', 3)];
  check('a drag puts the date last, and Speed is sorted',
    [['Speed', 'Address', 'Note <b>x</b>', 'Leases', 'Date'], ['Speed', 'desc']], wanted.slice(0, 2));
  p.win.fogRememberColWidths(p.win.fogTableParts(p.$('#one')[0], p.api('one')), [50, 20, 10, 10, 10]);
  p.api('one').state.save();
  const saved = JSON.parse(p.store[Object.keys(p.store).filter((name) => /\.one$/.test(name))[0]]);
  check('the sort is saved by the name of the column', [['c1', 'desc']], saved.fogOrder);
  check('and so are the widths', { c0: 0.1, c1: 0.5, c2: 0.2, c3: 0.1, c4: 0.1 },
    Object.fromEntries(Object.entries(saved.fogColWidths).sort()));
  p = await load(pages.lists, { store: p.store });
  check('a new load has the same columns, sort and rows', wanted, [p.heads('one'), p.sorted('one'), p.column('one', 3)]);

  // ------------------------------------------------------------- the height
  // jsdom has no layout: each node gets one box, so that it counts as shown.
  p.win.Element.prototype.getClientRects = () => [{}];
  p.win.fogAdjustAllTables();
  check('two lists in two cards keep the start height', ['55vh', '55vh'],
    ['one', 'two'].map((id) => p.box(id).find('.dt-scroll-body')[0].style.maxHeight));

  p = await load(pages.lists, { mode: 'paged' });
  check('with the setting "paged" a list has pages', [2, 0, 1],
    [p.trs('one').length, p.box('one').find('.dt-scroll-body').length, p.box('one').find('.dt-paging').length]);

  // ------------------------------------------------------- the Network pages
  const lists = {
    services: {
      netInterfacesTable: ['Interface', 'MAC', 'State', 'Link', 'Speed', 'Duplex', 'IPv4', 'IPv6'],
      netServicesTable: ['Service', 'Protocol/Port', 'Status', 'Listening on', 'Managed by'],
    },
    pxe: { netpxeTable: ['Check', 'Status', 'Detail'] },
    dns: { netdnsRequestsTable: ['Requested', 'By', 'Action', 'Name', 'State', 'Message', 'Done'] },
    settings: { netsettingsRequestsTable: ['Requested', 'By', 'State', 'Message', 'Done'] },
    relay: { relayTable: ['Scope', 'Service state', 'Return route', 'Leases', 'Result'] },
  };
  for (const [name, tables] of Object.entries(lists)) {
    p = await load(pages[name]);
    for (const [id, heads] of Object.entries(tables)) {
      check(id + ' is a table with all its columns', [true, heads], [p.isList(id), p.isList(id) ? p.heads(id) : []]);
    }
    if (name === 'services') {
      check('the interfaces by address: none, 9.0.0.1, 192.0.2.10', ['eth2', 'eth1', 'eth0 FOG interface'],
        (p.sort('netInterfacesTable', 6), p.column('netInterfacesTable', 0)));
      check('an unknown speed is on the left too', 3, p.$('#netInterfacesTable tbody td:nth-child(5).text-start').length);
      check('the ports sort by value, and the row with none is first',
        ['—', 'UDP/53', 'UDP/67', 'UDP/69', 'TCP/80', 'TCP/443', 'UDP/547', 'UDP/4011'], p.sort('netServicesTable', 1));
    }
    if (name === 'dns' || name === 'settings') {
      const id = Object.keys(tables)[0];
      const years = (texts) => texts.map((text) => (/20\d\d/.exec(text) || [])[0]);
      check(id + ': a tag in a message is text', ['<b>m</b>', 0],
        [p.column(id, name === 'dns' ? 5 : 3)[0], p.$('#' + id + ' tbody b').length]);
      check(id + ': the order of the server, then by date', [['2026', '2025'], ['2025', '2026']],
        [years(p.column(id, 0)), years(p.sort(id, 0))]);
    }
    if (name === 'relay') {
      check('relayTable: a message is text, and a search finds no tag', ['Failed<b>bad</b>', 0, 0],
        [p.column('relayTable', 1)[0], p.find('relayTable', 'small'), p.find('relayTable', '<br')]);
      p.sort('relayTable', 2);
      check('relayTable: the return route by the address of the router', ['B', 'C', 'A'],
        p.column('relayTable', 0).map((text) => text[0]));
    }
    check(name + ': no error', [], p.errors);
  }
  p = await load(pages['relay none']);
  check('with no relay scope there is no table of them', [0, 0], [p.$('#relayTable').length, p.$('.dt-container').length]);
  finish();
})();
NODEEOF
