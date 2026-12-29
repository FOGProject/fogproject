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
#  - each list of the Network pages has its ID and all its columns;
#  - so has each list of #4328, and a column with no heading has no sort and no
#    entry in the column menu;
#  - an answer of a paired server fills its row, also when a search or the
#    column menu hides it, and when the saved layout still loads;
#  - the maintenance hosts are a list again after a release, and their buttons
#    work;
#  - the boot files of each storage node are lists of their own.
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

// ------------------------------------------------ the lists of #4328
$db->responder = $answer = static function ($sql) {
    if (false !== strpos($sql, 'AS `reportedAt`')) {
        $share = [
            'nshKind' => 'nfs', 'nshAccess' => 'writable', 'nshPath' => '/srv/<b>p</b>', 'nshState' => 'on',
            'nshRev' => 'r', 'nshWanted' => null, 'nshWantedBy' => '', 'nshMessage' => '<b>m</b>', 'late' => 0,
            'wantedAt' => 0, 'age' => 1, 'nshWho' => '{"users":["<b>jane<\/b>"]}'
        ];
        return [
            ['nshName' => 'late', 'reportedAt' => 1798365601] + $share,
            ['nshName' => 'early', 'reportedAt' => 999999999] + $share
        ];
    }
    if (false !== strpos($sql, 'DISTINCT `nshMachine`')) {
        return [['nshMachine' => '1']];
    }
    if (false !== strpos($sql, 'FROM `nfsGroupMembers`')) {
        return [['ngmID' => 1, 'ngmHostname' => '192.0.2.1']];
    }
    if (false !== strpos($sql, 'AS `hostArch`')) {
        return [['id' => 1, 'host' => '<b>pc</b>', 'hostArch' => 'arm64', 'image' => 'R&D', 'imageArch' => 'x86_64']];
    }
    if (false !== strpos($sql, 'AS reportStatus')) {
        return array_map(static function ($id, $site) {
            return ['hostID' => $id, 'hostMaintenanceSiteID' => $site, 'hmMAC' => '02:00:00:00:00:0' . $id, 'reportStatus' => null];
        }, [9, 10, 8], [null, 10, 9]);
    }
    if (false !== strpos($sql, 'hardwareModelBundleAssoc')) {
        return [['hostID' => 1, 'hmbaBundleID' => 5, 'hmbaModelID' => 6]];
    }
    return null;
};
$signIn = static function (array $perms): void {
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
};
$draw = static function (string $class, string $method, array $arguments = [], array $fields = []): string {
    $class = new \ReflectionClass($class);
    $page = $class->newInstanceWithoutConstructor();
    foreach ($fields as $name => $value) {
        $page->{$name} = $value;
    }
    $method = $class->getMethod($method);
    if (PHP_VERSION_ID < 80100) {
        $method->setAccessible(true);
    }
    ob_start();
    $answer = $method->invoke($page, ...$arguments);
    return ob_get_clean() . $answer;
};
$obj = static function (string $class, string $child): string {
    // The object of the page, which only a real request loads.
    eval("class $child extends $class { public \$obj; }");
    return $child;
};
$node = (new \FOG\Items\StorageNode())->set('id', 1)->set('name', 'n');
$host = (new \FOG\Items\Host())->set('id', 1)->set('name', 'h');
$signIn(['*']);
$file = static function (string $name, $mtime) {
    return ['name' => $name, 'role' => 'kernel', 'role_label' => 'FOS Kernel', 'version' => '6.12', 'release' => '',
        'note' => 'none', 'installed' => 'text of ' . $name] + (null === $mtime ? [] : ['mtime' => $mtime]);
};
$out['bootfiles'] = $draw(
    \FOG\Pages\StorageNodeManagement::class,
    '_nodeVersionHtml',
    [json_encode(['node_vers' => '1', 'rows' => [
        $file('none', null), $file('arm64', 1798365601), $file('old<b>', 999999999), $file('text', '5" x="')
    ]])]
);
// NodeShares reads through the connection itself.
$db->rawConnection = new class($answer) {
    private $_answer;
    public function __construct(callable $answer)
    {
        $this->_answer = $answer;
    }
    public function prepare($sql)
    {
        return new FogFakeStatement(($this->_answer)($sql) ?? []);
    }
};
$shares = $obj(\FOG\Pages\StorageNodeManagement::class, 'SltNodePage');
$out['shares'] = $draw($shares, '_sharesTab', [1], ['obj' => $node]);
$signIn(['storagenode.view']);
$out['shares viewer'] = $draw($shares, '_sharesTab', [1], ['obj' => $node]);
$signIn(['*']);
$db->rawConnection = null;
$out['mismatch'] = $draw(\FOG\Pages\ImageManagement::class, 'architectures');
$peer = static function (int $id, string $name): array {
    return ['rsID' => $id, 'rsName' => $name];
};
$out['peers'] = $draw(
    \FOG\Pages\FOGConfigurationPage::class,
    '_peerVersionTable',
    [[$peer(1, '<b>one</b>'), $peer(2, 'two'), $peer(3, 'three')]]
);
$hosts = $obj(\FOG\Pages\HostManagement::class, 'SltHostPage');
$out['grants'] = $draw($hosts, 'hostBundleModelGrants', [], ['obj' => $host]);
$out['maintenance'] = $draw(\FOG\Pages\HostManagement::class, 'firmwareMaintenance');
$out['bundle'] = $draw(\FOG\Pages\BundleManagement::class, '_grantCard', ['bundle-granted-models', 'T', 'none', 'hardwaremodel', [3]]);
$medians = static function (string $label, int $computers, array $disk): array {
    return ['label' => $label, 'computers' => $computers, 'slow' => 0, 'medians' => [
        'disk' => array_map(static function ($rate) {
            return ['format' => 'zstd', 'sample' => '<b>i</b>', 'median' => $rate];
        }, $disk), 'network' => [], 'cpu' => []
    ]];
};
$out['models'] = $draw(
    \FOG\Reports\Performance_Report::class,
    '_modelTable',
    [[$medians('none', 9, []), $medians('fast', 10, [1000.4, 5]), $medians('slow', 100, [99.6])]]
);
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
const fs = require('fs');
const pages = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));

/** A page that arrives as doPageLoad() brings it. store holds the layouts. */
const load = async (html, options = {}) => {
  const win = open('<input type="hidden" id="pageLength" value="2">'
    + '<input type="hidden" id="scrollMode" value="' + (options.mode || '') + '"><div id="ajaxPageWrapper"></div>', { tables: true });
  const p = { win, $: win.$, store: options.store || {}, errors: [], requests: [], posts: [] };
  // The dialogs are stand-ins, and so is the server: answer() ends a request.
  win.bootstrap = { Modal: { getInstance: () => null } };
  win.$.fn.modal = function() { return this; };
  // jsdom has no layout, and the menu of a button asks for this.
  Object.defineProperty(win.HTMLElement.prototype, 'offsetParent', { get: () => win.document.body });
  win.$.hideModal = () => {};
  win.$.apiCall = (method, url, data, done) => { p.posts.push(data); done(null); };
  win.$.getJSON = (url) => win.$.ajax(url);
  win.$.ajax = (url, settings) => {
    const request = win.$.Deferred();
    p.requests.push({ url: settings ? url : url.url || url, options: settings || url, request });
    return request.promise();
  };
  p.answer = (part, data) => {
    const at = p.requests.findIndex((sent) => JSON.stringify([sent.url, sent.options.data]).includes(part));
    const sent = p.requests.splice(at, 1)[0];
    sent.request.resolve(data);
    if (sent.options.success) {
      sent.options.success.call(sent.options.context, data);
    }
  };
  p.script = (file) => { win.eval(fs.readFileSync('packages/web/management/js/fog/' + file, 'utf8')); };
  win.addEventListener('error', (e) => { p.errors.push(e.message); });
  win.fogPrefStore = (key, value) => { p.store[key] = value; };
  // Later, as a request answers: a table is built only then.
  // With options.hold, the layouts wait for release().
  const held = [];
  win.fogPrefFetch = (key, done) => {
    const send = () => done(null, p.store[key] || '');
    if (options.hold) {
      held.push(send);
    } else {
      win.setTimeout(send, 1);
    }
  };
  p.release = () => { options.hold = false; held.splice(0).forEach((send) => send()); return settle(win); };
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

  // ----------------------------------------------------- the lists of #4328
  const bootHeads = ['File', 'Role', 'Version', 'FOS Release', 'Installed Date'];
  const shareHeads = ['Name', 'Kind', 'Access', 'Folder', 'Who', 'State', 'Last report'];
  const others = {
    bootfiles: { storagenodeBootFilesTable: bootHeads },
    shares: { storagenodeSharesTable: shareHeads.concat('') },
    'shares viewer': { storagenodeSharesTable: shareHeads },
    mismatch: { imageArchMismatchTable: ['Host', 'Architecture', 'Assigned image', 'Image architecture'] },
    peers: {
      fogPeerVersionsTable: ['Server', 'Installed FOG version', 'Installed FOS boot files', 'Available FOG updates',
        'Status', 'Last successful version check'],
    },
    grants: { 'host-bundle-model-grants-table': ['Bundle', 'Hardware model'] },
    maintenance: { maintenanceHostsTable: ['Host ID', 'Boot MAC', 'Site ID', 'Firmware Report', ''] },
    bundle: { 'bundle-granted-models-table': ['Name'] },
    models: {
      performanceModelsTable: ['Model', 'Computers', 'Median disk', 'Median network (on the wire)', 'Median decompression',
        'Slow computers'],
    },
  };
  // The entries of the column menu, and the columns that a click can sort.
  const menu = (id) => {
    p.box(id).find('.buttons-colvis')[0].click();
    const names = p.$('.dt-button-collection .buttons-columnVisibility').toArray().map((b) => p.$(b).text().trim());
    p.$('.dt-button-background').trigger('click');
    return names;
  };
  const sortable = (id) => p.head(id).find('th').toArray().filter((th) => th.classList.contains('dt-orderable-asc'))
    .map((th) => p.$(th).text());
  const raw = (id) => [p.$('#' + id + ' tbody').find('b, i, script').length, p.$('#' + id + ' tbody [x]').length];
  for (const [name, tables] of Object.entries(others)) {
    p = await load(pages[name] || '');
    for (const [id, heads] of Object.entries(tables)) {
      const named = heads.filter(Boolean);
      if (!p.isList(id)) {
        check(name + ': ' + id + ' is a list', true, false);
        continue;
      }
      check(name + ': ' + id + ' is a list with all its columns', [true, heads], [/data-fog-list/.test(pages[name]), p.heads(id)]);
      check(name + ': a search and the column menu, and no "entries per page"', [1, 1, 0],
        ['.dt-search input', '.buttons-colvis', '.dt-length'].map((sel) => p.box(id).find(sel).length));
      check(name + ': each column with a name sorts and is in the menu', [named, named], [sortable(id), menu(id)]);
      check(name + ': a tag in a cell is text', [0, 0], raw(id));
      if (name === 'bootfiles') {
        check('boot files: the oldest first after those with no date', ['none', 'text', 'old<b>', 'arm64'],
          (p.sort(id, 4), p.column(id, 0)));
        check('boot files: then the newest', 'arm64', (p.sort(id, 4, 'desc'), p.column(id, 0)[0]));
        check('boot files: a search', 1, p.find(id, 'arm64'));
      }
      if (name === 'shares') {
        check('shares: by the last report', ['early', 'late'], (p.sort(id, 6), p.column(id, 0)));
        check('shares: the buttons', 2, p.$('#' + id + ' .node-share-switch').length);
      }
      if (name === 'shares viewer') {
        check('shares: a viewer has no buttons', 0, p.$('.node-share-switch').length);
      }
      if (name === 'mismatch') {
        check('architectures: the row keeps its color', 1, p.$('#' + id + ' tbody tr.table-danger').length);
      }
      if (name === 'maintenance') {
        check('maintenance: by the ID and by the site', [['8', '9', '10'], ['9', '8', '10']],
          [p.sort(id, 0), (p.sort(id, 2), p.column(id, 0))]);
      }
      if (name === 'models') {
        check('models: by the first median, as it shows', ['none', 'slow', 'fast'], (p.sort(id, 2), p.column(id, 0)));
        check('models: by the number of computers', ['9', '10', '100'], p.sort(id, 1));
        check('models: a search finds no tag', [1, 0], [p.find(id, '1000 (zstd, <b>i'), p.find(id, 'br')]);
      }
    }
    check(name + ': no error', [], p.errors);
  }

  // ------------------------------------------------------- the paired servers
  const about = 'about/fog.about.home.js';
  const peerID = 'fogPeerVersionsTable';
  const version = (label) => ({
    status: 'Reachable', checkedAt: '2026-12-29 10:00:00 UTC',
    versions: { label, key: [1, 20], build: {}, files: [{ name: 'bzImage<b>', version: '6.12', release: '' }] },
  });
  const peerText = (row, name) => p.$(p.api(peerID).cells(row, '').nodes().toArray()).filter('.peer-' + name).text();
  const updates = '<div id="fog-update-information"><table><tbody></tbody></table></div>';
  p = await load(updates + pages.peers);
  let hiddenRow = p.trs(peerID)[1];
  p.script(about);
  p.api(peerID).search('one').draw();
  p.answer('"id":"2"', version('1.9.<b>2'));
  check('a row that a search hides is filled', [false, '1.9.<b>2', 'Reachable', 'bzImage<b> 6.12'],
    [p.win.document.contains(hiddenRow)].concat(['version', 'status', 'fos'].map((name) => peerText(hiddenRow, name))));
  check('a search for its version finds it, and the search of the user stays', ['one', 1, 1],
    [p.api(peerID).search(), p.api(peerID).rows({ search: 'applied' }).count(), p.find(peerID, '1.9.<b>2')]);
  p.answer('updateinfo', { rows: [{ channel: 'c', version: '1.9.77', key: [1, 30], command: '' }] });
  check('so does the later answer with the updates', ['1.9.77', 1], [peerText(hiddenRow, 'updates'), p.find(peerID, '1.9.77')]);
  p.api(peerID).column(4).visible(false);
  p.requests.splice(p.requests.findIndex((sent) => sent.options.data && sent.options.data.id === '3'), 1)[0]
    .request.reject({ responseJSON: { status: 'Broken' } });
  p.api(peerID).column(4).visible(true);
  check('a failed request fills a column that is hidden', ['Broken', 1], [p.column(peerID, 4)[2], p.find(peerID, 'Broken')]);
  check('the status sorts by its new text', ['Broken', 'Checking…', 'Reachable'], p.sort(peerID, 4));
  p.api(peerID).colReorder.move(4, 0);
  p.answer('"id":"1"', { status: 'Moved' });
  check('and a column that was moved', [true, 1], [p.column(peerID, 0).includes('Moved'), p.find(peerID, 'Moved')]);
  check('no error', [], p.errors);

  p = await load(updates + pages.peers, { hold: true });
  p.script(about);
  p.answer('"id":"2"', version('1.9.2'));
  p.answer('updateinfo', { rows: [] });
  check('an answer before the saved layout is in the page', '1.9.2', p.$('.peer-version').eq(1).text());
  await p.release();
  check('and in the list when the layout is there', [1, 1], [p.find(peerID, '1.9.2'), p.find(peerID, 'Reachable')]);
  check('no error', [], p.errors);

  p = await load(updates + pages.peers, { mode: 'paged' });
  p.script(about);
  check('a server on a later page is asked too', ['1', '2', '3'],
    p.requests.map((sent) => (sent.options.data || {}).id).filter(Boolean));
  p.$('#ajaxPageWrapper').empty();
  p.answer('"id":"2"', version('1.9.2'));
  check('an answer after the user left: no error', [], p.errors);

  // ---------------------------------------------------- the maintenance hosts
  const hosts = 'maintenanceHostsTable';
  // The page that the server sends after the release of host 10.
  const less = pages.maintenance.replace(/<tr><td data-order="10">.*?<\/tr>/, '');
  const ask = (id) => {
    p.$(p.api(hosts).rows().nodes().toArray()).find('[data-id="' + id + '"]').trigger('click');
    p.$('#confirmMaintenanceRelease').trigger('click');
    return p.posts.length ? p.posts[p.posts.length - 1].maintenanceHostID : null;
  };
  p = await load(pages.maintenance);
  p.script('host/fog.host.firmwareMaintenance.js');
  p.sort(hosts, 0, 'desc');
  p.api(hosts).search('00:010').draw();
  check('the button works after a sort and a search', [1, 10], [p.trs(hosts).length, ask(10)]);
  p.answer('firmwareMaintenance', less);
  await settle(p.win);
  check('after a release the hosts are a list again', [true, 1, 1, ['9', '8'], ''],
    [p.isList(hosts), p.$('.dt-container').length, p.$('#maintenanceHosts > p').length, p.column(hosts, 0), p.api(hosts).search()]);
  check('and the buttons work', 8, ask(8));
  p.answer('firmwareMaintenance', '<p>an error page</p>');
  await settle(p.win);
  check('an answer without the list changes nothing', [true, 2], [p.isList(hosts), p.trs(hosts).length]);
  ask(9);
  p.answer('firmwareMaintenance', '<div id="maintenanceHosts"><p>none</p></div>');
  await settle(p.win);
  check('the last release leaves the text', ['none', 0], [p.$('#maintenanceHosts').text(), p.$('.dt-container').length]);
  check('no error', [], p.errors);

  p = await load(pages.maintenance, { hold: true });
  p.script('host/fog.host.firmwareMaintenance.js');
  for (const [id, page] of [[10, less], [9, less.replace(/<tr><td data-order="9">.*?<\/tr>/, '')]]) {
    p.$('.maintenance-release[data-id="' + id + '"]').trigger('click');
    p.$('#confirmMaintenanceRelease').trigger('click');
    p.answer('firmwareMaintenance', page);
  }
  // A third answer is an error page: it does not take the good one away.
  p.$('#confirmMaintenanceRelease').trigger('click');
  p.answer('firmwareMaintenance', '<p>an error page</p>');
  await p.release();
  await settle(p.win);
  check('two releases before the saved layout: the list of the last one', [true, ['8'], 1, []],
    [p.isList(hosts), p.column(hosts, 0), p.$('.dt-container').length, p.errors]);

  // -------------------------------------------- the boot files in the browser
  // Bootstrap gives a panel this class while it opens or closes.
  const panel = (id) => '<div class="collapsing" ' + (id ? 'id="nodekernvers-' + id + '"' : '') + '><div class="kernvers" urlcall="https://n' + id + '/k"></div></div>';
  const bootFile = (name, more) => Object.assign({ name, role: 'kernel', version: '6.12', installed: 'on ' + name }, more);
  const texts = { file_lang: 'File', role_lang: 'Role', version_lang: 'Version', release_lang: 'FOS Release', ins_lang: 'Installed Date' };
  p = await load(panel(7) + panel(12) + panel(''));
  p.script(about);
  p.answer('../k', JSON.stringify(Object.assign({ rows: [
    bootFile('a'), bootFile('b<b>', { mtime: 1798365601 }), bootFile('c', { mtime: 999999999 }),
    bootFile('d', { mtime: '1" x="' }), bootFile('old', { mtime: 5, backup: true }),
  ] }, texts)));
  p.answer('../k', JSON.stringify(Object.assign({ rows: [bootFile('z'), bootFile('y')] }, texts)));
  p.answer('../k', JSON.stringify(Object.assign({ rows: [bootFile('x')] }, texts)));
  await settle(p.win);
  check('the boot files of each node are a list, and so are the backups',
    [['nodeBootFiles7', 'nodeBootBackups7', 'nodeBootFiles12', 'nodeBootFiles3'], [true, true, true, true]],
    [p.$('table[data-fog-list][id]').toArray().map((node) => node.id),
      ['nodeBootFiles7', 'nodeBootBackups7', 'nodeBootFiles12', 'nodeBootFiles3'].map(p.isList)]);
  if (p.isList('nodeBootFiles7')) {
    check('with the headings and the classes of listTable()', [bootHeads, true],
      [p.heads('nodeBootFiles7'), p.$('#nodeBootFiles7').is('.display.table.table-bordered.table-striped')]);
    check('a date sorts by its value', ['a', 'd', 'c', 'b<b>'], (p.sort('nodeBootFiles7', 4), p.column('nodeBootFiles7', 0)));
    check('and by its text when the node sends none', ['on y', 'on z'], p.sort('nodeBootFiles12', 4));
    check('a value of a node is text', [0, 0], raw('nodeBootFiles7'));
    let adjusted = 0;
    p.win.fogSizeScroller = () => { adjusted++; };
    p.$('details')[0].dispatchEvent(new p.win.Event('toggle'));
    check('an opened section measures its table again', true, adjusted > 0);
    adjusted = 0;
    p.$('#nodekernvers-7').trigger('shown.bs.collapse');
    check('and so does an opened panel', true, adjusted > 0);
  }
  check('no error', [], p.errors);
  finish();
})();
NODEEOF
