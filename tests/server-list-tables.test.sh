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
#  - so has each list of #4328;
#  - an answer of a paired server fills its row, also when a search or the
#    column menu hides it, and when the saved layout still loads;
#  - in the four lists of #4362 a click on a cell selects the row, and the
#    buttons are below the list: when they are off, with which hint, and which
#    requests they send, one after another. The list is the maintenance hosts,
#    the shares and the image stores of a node, or the installed software;
#  - so it is on the Image Stores page (#4248), and its rename sends the store of
#    the dialog, keeps a refusal there, and brings a new list;
#  - the maintenance hosts are a list again after a release;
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
$shareRows = [['nshName' => 'late', 'reportedAt' => 1798365601], ['nshName' => 'early', 'reportedAt' => 999999999]];
$db->responder = $answer = static function ($sql) use (&$shareRows) {
    if (false !== strpos($sql, 'AS `reportedAt`')) {
        $share = [
            'nshKind' => 'nfs', 'nshAccess' => 'writable', 'nshPath' => '/srv/<b>p</b>', 'nshState' => 'on',
            'nshRev' => 'r', 'nshWanted' => null, 'nshWantedBy' => '', 'nshMessage' => '<b>m</b>', 'late' => 0,
            'wantedAt' => 0, 'age' => 1, 'nshWho' => '{"users":["<b>jane<\/b>"]}', 'reportedAt' => 1798365601
        ];
        return array_map(static function (array $row) use ($share): array {
            return $row + $share;
        }, $shareRows);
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
$shareRows = [
    ['nshName' => 'on<b>', 'nshRev' => 'r1'], ['nshName' => 'off', 'nshRev' => 'r2', 'nshState' => 'off'],
    ['nshName' => 'waits', 'nshRev' => 'r3', 'nshWanted' => 'off', 'nshWantedBy' => 'x'],
    ['nshName' => 'broken', 'nshRev' => 'r4', 'nshState' => 'not active']
];
$out['shares states'] = $draw($shares, '_sharesTab', [1], ['obj' => $node]);
$db->rawConnection = null;
$store = static function (string $folder, string $label, string $record, string $live, bool $canRenew): array {
    return [
        'folder' => $folder, 'record' => $record, 'live' => $live, 'color' => 'warning', 'label' => $label,
        'texts' => ['One <b>sentence</b>.'], 'canRenew' => $canRenew
    ];
};
$storePage = \FOG\Pages\StorageNodeManagement::class;
$storeList = [[
    $store('/images', 'OK', str_repeat('a', 32), str_repeat('a', 32), false),
    // Both read as a number, and a number loses them.
    $store('/data/<b>two</b>', 'Another ID', '00000000000000000000000000000012', '12345678901234567890123456789012', true),
    $store('/data/three', 'ID lost', str_repeat('b', 32), '', true)
]];
$out['stores'] = $draw($storePage, '_storesCard');
$out['store rows'] = $draw($storePage, '_storeRows', $storeList);
$signIn(['storagenode.view', 'storagenode.edit']);
$out['stores editor'] = $draw($storePage, '_storesCard');
$out['store rows editor'] = $draw($storePage, '_storeRows', $storeList);
$signIn(['*']);
// ImageStores reads through the connection itself.
$drawStores = static function (string $name, string $method) use ($db, $draw): string {
    // ImageStores and StoreMinimum both read these rows.
    $store = static function (int $id, string $name, string $node, string $path, int $minFree): array {
        return ['istID' => $id, 'istName' => $name, 'ngmID' => $id, 'ngmMemberName' => $node, 'ngmIsEnabled' => '1', 'ispPath' => $path,
            'ispAttachedStoreID' => $id, 'ispNodeID' => $id, 'snpID' => $id, 'snpFtpPath' => $path, 'snpMinFree' => $minFree];
    };
    $rows = [$store(5, $name, 'node<b>1</b>', '/a"b', 0), $store(6, '12', 'node2', '/images', 53687091200)];
    $db->rawConnection = new class($rows) {
        private $_rows;
        public function __construct(array $rows)
        {
            $this->_rows = $rows;
        }
        public function prepare($sql)
        {
            return new FogFakeStatement($this->_rows);
        }
    };
    $html = $draw(\FOG\Pages\ImageStoreManagement::class, $method);
    $db->rawConnection = null;
    return $html;
};
$out['image stores'] = $drawStores('', 'index');
$out['image stores named'] = $drawStores('<script>"x"</script>', 'index');
$out['image stores after'] = $drawStores('Main NAS', '_list');
$signIn(['storagenode.view']);
$out['image stores viewer'] = $drawStores('', 'index');
$signIn(['*']);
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
$out['software'] = $draw($hosts, 'hostInstalledSoftware', [], ['obj' => $host]);
$signIn(['host.view', 'host.edit']);
$out['software viewer'] = $draw($hosts, 'hostInstalledSoftware', [], ['obj' => $host]);
$signIn(['*']);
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
const { open, check, settle: settleOnly, ready, finish } = require('./tests/lib/fog-page.js');
const fs = require('fs');
const pages = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));

// With a held layout, no table gets ready.
const settle = (win) => (win.isHeld ? settleOnly(win) : ready(win));

/** A page that arrives as doPageLoad() brings it. store holds the layouts. */
const load = async (html, options = {}) => {
  const win = open('<input type="hidden" id="pageLength" value="2">'
    + '<input type="hidden" id="scrollMode" value="' + (options.mode || '') + '"><div id="ajaxPageWrapper"></div>',
  { tables: true, address: options.address });
  const p = { win, $: win.$, store: options.store || {}, errors: [], requests: [], sent: [], notes: [], reloads: 0 };
  // The dialogs are stand-ins, and so is the server: answer() and refuse() end
  // a request.
  win.bootstrap = { Modal: { getInstance: () => null } };
  win.$.fn.modal = function(what) {
    if (what === 'hide' && this.hasClass('show')) {
      this.trigger('hide.bs.modal');
    }
    return this.toggleClass('show', what === 'show');
  };
  win.Pace.track = win.Pace.ignore = (work) => work();
  // jsdom has no layout, and the menu of a button asks for this.
  Object.defineProperty(win.HTMLElement.prototype, 'offsetParent', { get: () => win.document.body });
  win.$.notify = (...note) => { p.notes.push(note); };
  win.$.reloadKeepingToasts = () => { p.reloads++; };
  win.$.getJSON = (url) => win.$.ajax(url);
  win.$.ajax = (url, settings) => {
    const request = win.$.Deferred();
    const options = settings || url;
    p.requests.push({ url: options.url || url, options, request });
    p.sent.push([options.url || url, options.data]);
    return request.promise();
  };
  const take = (part) => {
    const at = p.requests.findIndex((sent) => JSON.stringify([sent.url, sent.options.data]).includes(part));
    if (at < 0) {
      throw new Error('no open request has ' + part);
    }
    return p.requests.splice(at, 1)[0];
  };
  p.answer = (part, data) => {
    const sent = take(part);
    sent.request.resolve(data);
    if (sent.options.success) {
      sent.options.success.call(sent.options.context, data, 'success', { status: 200 });
    }
  };
  p.refuse = (part, status, error, more) => {
    const sent = take(part);
    const answer = { status, statusText: status ? 'error' : 'abort', responseJSON: error && { error, ...more } };
    sent.request.reject(answer);
    sent.options.error.call(sent.options.context, answer, 'error');
  };
  // The fields of each request to a sub, and how many of them are open.
  p.to = (sub) => p.sent.filter((sent) => sent[0].includes('sub=' + sub + '&') || sent[0].endsWith('sub=' + sub))
    .map((sent) => sent[1]);
  p.open = (sub) => p.requests.filter((sent) => sent.url.includes('sub=' + sub)).length;
  // Is it off, and its hint.
  p.button = (sel) => [p.$(sel).prop('disabled'), p.$(sel).attr('title') || ''];
  p.click = (sel) => { p.$(sel)[0].click(); };
  // A click on the row that has this text in a cell.
  p.pick = (id, ...names) => names.forEach((name) => {
    p.api(id).rows().nodes().toArray().find((tr) => p.$(tr).children().toArray().some((td) => p.$(td).text() === name))
      .children[0].click();
  });
  p.items = (sel) => p.$(sel).children().toArray().map((item) => p.$(item).text());
  p.isShown = (sel) => p.$(sel).hasClass('show');
  p.script = (file) => { win.eval(fs.readFileSync('packages/web/management/js/fog/' + file, 'utf8')); };
  win.addEventListener('error', (e) => { p.errors.push(e.message); });
  win.fogPrefStore = (key, value) => { p.store[key] = value; };
  // Later, as a request answers: a table is built only then.
  // With options.hold, the layouts wait for release().
  const held = [];
  win.isHeld = !!options.hold;
  win.fogPrefFetch = (key, done) => {
    const send = () => done(null, p.store[key] || '');
    if (options.hold) {
      held.push(send);
    } else {
      win.setTimeout(send, 1);
    }
  };
  p.release = () => { options.hold = win.isHeld = false; held.splice(0).forEach((send) => send()); return settle(win); };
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
    shares: { storagenodeSharesTable: shareHeads },
    'shares viewer': { storagenodeSharesTable: shareHeads },
    mismatch: { imageArchMismatchTable: ['Host', 'Architecture', 'Assigned image', 'Image architecture'] },
    peers: {
      fogPeerVersionsTable: ['Server', 'Installed FOG version', 'Installed FOS boot files', 'Available FOG updates',
        'Status', 'Last successful version check'],
    },
    grants: { 'host-bundle-model-grants-table': ['Bundle', 'Hardware model'] },
    maintenance: { maintenanceHostsTable: ['Host ID', 'Boot MAC', 'Site ID', 'Firmware Report'] },
    stores: { 'storagenode-stores-table': ['Folder', 'State'] },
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
      if (!p.isList(id)) {
        check(name + ': ' + id + ' is a list', true, false);
        continue;
      }
      check(name + ': ' + id + ' is a list with all its columns', [true, heads], [/data-fog-list/.test(pages[name]), p.heads(id)]);
      check(name + ': a search and the column menu, and no "entries per page"', [1, 1, 0],
        ['.dt-search input', '.buttons-colvis', '.dt-length'].map((sel) => p.box(id).find(sel).length));
      check(name + ': each column sorts and is in the menu', [heads, heads], [sortable(id), menu(id)]);
      check(name + ': a tag in a cell is text, and no row has a button', [0, 0, 0], raw(id).concat(p.$('#' + id + ' tbody button').length));
      if (name === 'bootfiles') {
        check('boot files: the oldest first after those with no date', ['none', 'text', 'old<b>', 'arm64'],
          (p.sort(id, 4), p.column(id, 0)));
        check('boot files: then the newest', 'arm64', (p.sort(id, 4, 'desc'), p.column(id, 0)[0]));
        check('boot files: a search', 1, p.find(id, 'arm64'));
      }
      if (name === 'shares') {
        check('shares: by the last report', ['early', 'late'], (p.sort(id, 6), p.column(id, 0)));
        check('shares: Turn off, amber, and then Turn on, gray, on the left', [['Turn off', true], ['Turn on', true]],
          p.$('.btn-actionbox button').toArray().map((b, i) =>
            [p.$(b).text(), p.$(b).is('.float-start.btn-' + ['warning', 'secondary'][i])]));
      }
      if (name === 'shares viewer') {
        check('shares: a viewer has no button and the reason, and cannot select a row', [0, 1, false],
          [p.$('.btn-actionbox').length, p.$('p.text-muted').length, p.api(id).init().select]);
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
  const less = pages.maintenance.replace(/<tr[^>]*><td data-order="10">.*?<\/tr>/, '');
  const first = 'Select one or more rows first';
  const noAnswer = 'The server gave no answer.';
  const release = '#maintenanceRelease';
  const confirmRelease = '#confirmMaintenanceRelease';
  const releaseUrl = 'firmwareMaintenance';
  const macs = { 8: '02:00:00:00:00:08', 9: '02:00:00:00:00:09', 10: '02:00:00:00:00:010' };
  // Each cell of the first row selects it, and the next click takes that back.
  const eachCell = (id) => p.$(p.trs(id)[0]).children().toArray().map((cell) => {
    cell.click();
    const count = p.api(id).rows({ selected: true }).count();
    cell.click();
    return [count, p.api(id).rows({ selected: true }).count()];
  });
  const works = (id) => p.heads(id).map(() => [1, 0]);
  // The posts of the release, without the reads of the list.
  const released = () => p.to(releaseUrl).filter((data) => data.maintenanceHostID).map((data) => Number(data.maintenanceHostID));

  p = await load(pages.maintenance);
  p.script('host/fog.host.firmwareMaintenance.js');
  check('maintenance: with no selection the button is off, with its hint', [true, first], p.button(release));
  check('maintenance: one red button on the left, directly below the list', [1, true],
    [p.box(hosts).next('.btn-actionbox').find('button').length, p.$(release).is('.btn-danger.float-start')]);
  check('maintenance: a click on any cell selects the row', works(hosts), eachCell(hosts));
  p.pick(hosts, macs[8], macs[9], macs[10]);
  p.sort(hosts, 0);
  check('maintenance: the rows stay selected after a sort, and the button is on', [3, false, ''],
    [p.api(hosts).rows({ selected: true }).count()].concat(p.button(release)));
  p.click(release);
  check('the dialog lists the MAC of each host, and nothing is sent', [true, [macs[8], macs[9], macs[10]], []],
    [p.isShown('#maintenanceReleaseModal'), p.items('#maintenanceReleaseMacs'), p.sent]);
  p.click(confirmRelease);
  check('one request goes out, and both buttons are off', [[8], 1, true, true],
    [released(), p.open(releaseUrl), p.button(release)[0], p.button(confirmRelease)[0]]);
  p.pick(hosts, macs[8]);
  check('a new selection leaves the button off', true, p.button(release)[0]);
  p.answer(releaseUrl, { msg: 'x', title: 'y' });
  check('the second one goes out after the first answer', [[8, 9], 1], [released(), p.open(releaseUrl)]);
  p.refuse(releaseUrl, 409, 'Finish or cancel the live firmware task before releasing the host.');
  check('a refusal does not stop the third, and the row that is not selected any more still counts', [[8, 9, 10], 1, []],
    [released(), p.open(releaseUrl), p.notes]);
  p.answer(releaseUrl, { msg: 'x', title: 'y' });
  check('one message: how many, and the refused MAC with the reason',
    [['Release Reservation', '2 released\n' + macs[9] + ': Finish or cancel the live firmware task before releasing the host.', 'warning']],
    p.notes);
  check('the dialog closes, and the list is read once', [false, 4, 1], [p.isShown('#maintenanceReleaseModal'), p.sent.length, p.open(releaseUrl)]);
  p.answer(releaseUrl, less);
  await settle(p.win);
  check('after a release the hosts are a list again, with the saved sort', [true, 1, 1, 1, ['8', '9']],
    [p.isList(hosts), p.$('.dt-container').length, p.$('.btn-actionbox').length, p.$('#maintenanceHosts > p').length, p.column(hosts, 0)]);
  check('and the new button is off, with its hint', [true, first], p.button(release));

  p.pick(hosts, macs[8], macs[9]);
  p.api(hosts).search(macs[8]).draw();
  p.click(release);
  check('a row that a search hides is not in the dialog', [macs[8]], p.items('#maintenanceReleaseMacs'));
  p.$('#maintenanceReleaseModal').modal('hide');
  p.api(hosts).search('nothing').draw();
  check('with each selected row hidden the button is off, with its hint', [2, true, first],
    [p.api(hosts).rows({ selected: true }).count()].concat(p.button(release)));
  p.api(hosts).search('').draw();
  check('and on again without the search', [false, ''], p.button(release));

  p.sent.length = 0;
  p.click(release);
  p.click(confirmRelease);
  p.$('#maintenanceReleaseModal').modal('hide');
  check('Cancel during the run leaves the button off until the last answer', true, p.button(release)[0]);
  p.answer(releaseUrl, {});
  check('and stops the host that is not sent', [[8], 'Release Reservation', '1 released'], [released()].concat(p.notes[1].slice(0, 2)));
  p.answer(releaseUrl, '<p>an error page</p>');
  await settle(p.win);
  check('an answer without the list changes nothing, and the button is on', [true, 2, false],
    [p.isList(hosts), p.trs(hosts).length, p.button(release)[0]]);

  p.sent.length = 0;
  p.click(release);
  p.click(confirmRelease);
  p.refuse(releaseUrl, 0);
  check('no answer: nothing more is sent, and the message names each host', [[8], '0 released\n' + macs[8] + ': ' + noAnswer + '\n' + macs[9] + ': ' + noAnswer, 'error'],
    [released()].concat(p.notes[2].slice(1)));
  p.answer(releaseUrl, less);
  await settle(p.win);
  p.pick(hosts, macs[8]);
  p.click(release);
  p.click(confirmRelease);
  p.win.$.pageLoading = () => true;
  p.refuse(releaseUrl, 0);
  check('a person who leaves the page gets no message', 3, p.notes.length);
  p.answer(releaseUrl, '<div id="maintenanceHosts"><p>none</p></div>');
  await settle(p.win);
  check('the last release leaves the text', ['none', 0], [p.$('#maintenanceHosts').text(), p.$('.dt-container').length]);
  check('no error', [], p.errors);

  // ------------------------------------------------------ the shares of a node
  const nodePage = { address: '?node=storagenode&sub=edit&id=7' };
  const nodeScript = 'storagenode/fog.storagenode.edit.js';
  const shares = 'storagenodeSharesTable';
  const [off, on] = ['#storagenode-shares-off', '#storagenode-shares-on'];
  const setAlready = 'The selected shares are set to that already.';
  const sharesPage = () => '<div id="storagenode-shares">' + pages['shares states'] + '</div>';
  p = await load(sharesPage(), nodePage);
  p.script(nodeScript);
  check('shares: with no selection both buttons are off, with the hint', [[true, first], [true, first]], [off, on].map(p.button));
  check('shares: a click on any cell selects the row', works(shares), eachCell(shares));
  p.pick(shares, 'off');
  check('shares: one that is off can only be turned on', [[true, setAlready], [false, '']], [off, on].map(p.button));
  p.pick(shares, 'on<b>');
  check('shares: with one of each both are on', [[false, ''], [false, '']], [off, on].map(p.button));
  p.click(off);
  check('Turn off sends the one that is on, with its rev', [{ share: 'on<b>', rev: 'r1', want: 'off' }], p.to('switchshare'));
  check('to this node, and both buttons are off meanwhile', [true, true, true],
    [p.sent[0][0].endsWith('&id=7'), p.button(off)[0], p.button(on)[0]]);
  p.answer('switchshare', {});
  check('one message, and the page is read again on this tab', [[['Turn off', 'Shares that the node is asked to turn off: 1', 'success']], 1, '#storagenode-shares'],
    [p.notes, p.reloads, p.win.location.hash]);

  p = await load(sharesPage(), nodePage);
  p.script(nodeScript);
  p.pick(shares, 'waits');
  check('shares: a wish for off counts as off', [[true, setAlready], [false, '']], [off, on].map(p.button));
  p.click(on);
  check('so the person can take it back', [{ share: 'waits', rev: 'r3', want: 'on' }], p.to('switchshare'));
  p.refuse('switchshare', 409, 'changed');
  check('a refusal has its reason, and the page is read again', [[['Turn on', 'Shares that the node is asked to turn on: 0\nwaits: changed', 'error']], 1],
    [p.notes, p.reloads]);

  p = await load(sharesPage(), nodePage);
  p.script(nodeScript);
  p.pick(shares, 'broken');
  check('shares: one that is not on or off has both buttons', [[false, ''], [false, '']], [off, on].map(p.button));
  p.pick(shares, 'on<b>');
  p.api(shares).search('broken').draw();
  p.click(off);
  check('shares: a hidden row is not sent', ['broken', 1], [p.to('switchshare')[0].share, p.open('switchshare')]);
  p.refuse('switchshare', 0);
  check('no answer: a message, no reload, and the buttons work', [[['Turn off', 'Shares that the node is asked to turn off: 0\nbroken: ' + noAnswer, 'error']], 0, [false, '']],
    [p.notes, p.reloads, p.button(off)]);
  p.api(shares).search('nothing').draw();
  check('shares: with each selected row hidden both are off, with the hint', [[true, first], [true, first]], [off, on].map(p.button));
  p.api(shares).search('').draw();
  p.click(off);
  p.answer('switchshare', {});
  p.win.$.pageLoading = () => true;
  p.refuse('switchshare', 0);
  check('a person who leaves gets no message and no reload', [1, 0], [p.notes.length, p.reloads]);
  p.click(off);
  check('and the share that worked is not sent again', ['broken', 'on<b>', 'broken', 'broken'], p.to('switchshare').map((data) => data.share));
  check('no error', [], p.errors);

  // ------------------------------------------------ the image stores of a node
  const stores = 'storagenode-stores-table';
  const renewOpen = '#storagenode-stores-new';
  const renew = '#storagenode-store-renew';
  const two = '/data/<b>two</b>';
  const storesPage = async (rows, options) => {
    p = await load(pages.stores, Object.assign({}, nodePage, options));
    p.script(nodeScript);
    p.click('#storagenode-stores-refresh');
    p.answer('storestate', { rows });
    await settle(p.win);
  };
  await storesPage(pages['store rows']);
  check('stores: the rows of the answer are in the list, and no row has a button', [true, ['/images', two, '/data/three'], 0],
    [p.isList(stores), p.column(stores, 0), p.$('#' + stores + ' tbody button').length]);
  check('stores: one amber button directly below the list, off with the hint', [1, true, true, first],
    [p.box(stores).next('.btn-actionbox').find('button').length, p.$(renewOpen).is('.btn-warning.float-start')].concat(p.button(renewOpen)));
  check('stores: a click on any cell selects the row', works(stores), eachCell(stores));
  p.pick(stores, '/images');
  check('stores: a folder that cannot be renewed leaves it off, with the reason', [true, 'The selected stores need no new ID.'], p.button(renewOpen));
  p.pick(stores, two, '/data/three');
  check('stores: one that can turns it on', [false, ''], p.button(renewOpen));
  p.click(renewOpen);
  check('the dialog names the two that it changes, and the one that it does not',
    [true, [two + ' (Another ID)', '/data/three (ID lost)'], false, ['/images (OK)'], []],
    [p.isShown('#storagenode-store-modal'), p.items('#storagenode-store-folders'), p.$('#storagenode-store-same').hasClass('d-none'),
      p.items('#storagenode-store-same ul'), p.to('storenew')]);
  p.click(renew);
  check('one request at a time, with what the page showed',
    [[{ folder: two, record: '00000000000000000000000000000012', live: '12345678901234567890123456789012' }], true, true, true],
    [p.to('storenew'), p.button(renew)[0], p.button(renewOpen)[0], p.button('#storagenode-stores-refresh')[0]]);
  p.refuse('storenew', 409, 'The folder changed.');
  check('then the other one', [2, { folder: '/data/three', record: 'b'.repeat(32), live: '' }], [p.to('storenew').length, p.to('storenew')[1]]);
  p.answer('storenew', {});
  check('one message, the dialog closes, and the rows are read again',
    [[['Use as a new image store', 'New image stores: 1\n' + two + ': The folder changed.', 'warning']], false, 2],
    [p.notes, p.isShown('#storagenode-store-modal'), p.to('storestate').length]);
  p.answer('storestate', { rows: pages['store rows'] });
  await settle(p.win);
  check('stores: a read takes the selection away', [3, 0, [true, first]],
    [p.trs(stores).length, p.api(stores).rows({ selected: true }).count(), p.button(renewOpen)]);
  p.pick(stores, two, '/data/three');
  p.api(stores).search('three').draw();
  p.click(renewOpen);
  check('stores: a hidden row is not in the dialog', [['/data/three (ID lost)'], true],
    [p.items('#storagenode-store-folders'), p.$('#storagenode-store-same').hasClass('d-none')]);
  p.click(renew);
  p.win.$.pageLoading = () => true;
  p.refuse('storenew', 0);
  check('a person who leaves gets no message and no read', [1, 2], [p.notes.length, p.to('storestate').length]);
  check('no error', [], p.errors);

  await storesPage(pages['store rows'], { hold: true });
  await p.release();
  await settle(p.win);
  check('stores: an answer before the saved layout is in the list', [true, 3, []], [p.isList(stores), p.trs(stores).length, p.errors]);
  p = await load(pages['stores editor'], nodePage);
  p.script(nodeScript);
  p.click('#storagenode-stores-refresh');
  p.answer('storestate', { rows: pages['store rows editor'] });
  check('stores: without full access there is no button, no data and no selection', [3, 0, 0, false],
    [p.trs(stores).length, p.$('.btn-actionbox').length, p.$('#' + stores + ' tr[data-folder]').length, p.api(stores).init().select]);

  // ------------------------------------------------------- the Image Stores page
  const named = 'imagestores-table';
  const rename = '#imagestore-rename';
  const save = '#imagestore-save';
  const onlyOne = 'Select only one row';
  const automatic = 'node<b>1</b>: /a"b';
  const tagged = '<script>"x"</script>';
  const imageStoresPage = async (html, options) => {
    p = await load(html, options);
    p.script('imagestores/fog.imagestores.list.js');
  };
  const dialog = () => [p.isShown('#imagestore-rename-modal'), p.$('#imagestore-name').val(), p.$('#imagestore-name').attr('placeholder')];
  const refusalText = () => p.$('#imagestore-refusal').text();
  await imageStoresPage(pages['image stores']);
  check('image stores: a list with a name, the folders and the minimum', [true, ['Name', 'Folders', 'Minimum free space'], ['12', automatic], ['12', automatic]],
    [p.isList(named), p.heads(named), p.sort(named, 0), (p.sort(named, 2, 'desc'), p.column(named, 0))]);
  check('image stores: one button directly below the list, off with the hint', [1, true, true, first],
    [p.box(named).next('.btn-actionbox').find('button').length, p.$(rename).is('.btn-secondary.float-start')].concat(p.button(rename)));
  check('image stores: a click on any cell selects the row', works(named), eachCell(named));
  p.pick(named, '12', automatic);
  check('image stores: with two rows the button is off, with the reason', [true, onlyOne], p.button(rename));
  p.pick(named, '12');
  check('image stores: with one row it is on', [false, ''], p.button(rename));
  p.click(rename);
  check('the dialog of an automatic name is empty, with that name as the hint', [true, '', automatic], dialog());
  check('a name with a tag is text', [0, 0], [p.$('#ajaxPageWrapper td b').length, p.$('#ajaxPageWrapper script').length]);
  p.$('#imagestore-name').val('Main NAS');
  p.click(save);
  check('Save sends the store and the name, once', [[{ id: '5', name: 'Main NAS' }], true, true],
    [p.to('rename'), p.button(save)[0], p.button(rename)[0]]);
  p.refuse('rename', 400, 'The name is <b>bad</b>.');
  check('a refusal stays in the dialog as text, and Save works again', [true, 'The name is <b>bad</b>.', 'Main NAS', false],
    [dialog()[0], refusalText(), dialog()[1], p.button(save)[0]]);
  p.click(save);
  check('the next try takes the refusal away', ['', 2], [refusalText(), p.to('rename').length]);
  p.refuse('rename', 0);
  check('no answer says so', [true, noAnswer], [dialog()[0], refusalText()]);
  p.click(save);
  p.answer('rename', { title: 'x', msg: 'y', list: pages['image stores after'] });
  await settle(p.win);
  check('after a save the dialog closes, and the new list is a list again', [false, true, 1, 1, ['Main NAS', '12']],
    [dialog()[0], p.isList(named), p.$('.dt-container').length, p.$('.btn-actionbox').length, p.sort(named, 0, 'desc')]);
  check('with the button off and its hint', [true, first], p.button(rename));
  p.pick(named, 'Main NAS');
  check('and on for one row', [false, ''], p.button(rename));
  p.click(rename);
  check('the dialog has the new name', [true, 'Main NAS', automatic, '', false], dialog().concat(refusalText(), p.button(save)[0]));
  p.$('#imagestore-rename-modal').modal('hide');
  p.pick(named, 'Main NAS', '12');
  p.click(rename);
  check('a name that reads as a number is kept as it is', [true, '12', 'node2: /images'], dialog());
  const minFree = p.$('#imagestoreminfree');
  const unit = p.$('#imagestoreunit');
  check('with its minimum and the unit', ['50', 'GB'], [minFree.val(), unit.val()]);
  p.click(save);
  check('and the other store is sent, without the minimum that nobody changed', { id: '6', name: '12' }, p.to('rename')[3]);
  p.refuse('rename', 400, 'No.');
  unit.val('TB');
  p.click(save);
  check('a new unit is a change', { id: '6', name: '12', minfree: '50', unit: 'TB' }, p.to('rename')[4]);
  p.refuse('rename', 400, 'No.');
  minFree.val(' ');
  p.click(save);
  check('an empty minimum is a change', { id: '6', name: '12', minfree: '', unit: 'TB' }, p.to('rename')[5]);
  p.$('#ajaxPageWrapper').html('<p>another page</p>');
  p.answer('rename', { title: 'x', msg: 'y', list: pages['image stores after'] });
  check('an answer after the user left changes nothing', 'another page', p.$('#ajaxPageWrapper').text());
  check('no error', [], p.errors);

  await imageStoresPage(pages['image stores named']);
  check('a name with a tag and quotes is text in the list', [['12', tagged], 0], [p.column(named, 0), p.$('#ajaxPageWrapper script').length]);
  p.pick(named, tagged);
  p.click(rename);
  check('and in the dialog', [true, tagged, automatic], dialog());
  check('no error', [], p.errors);

  await imageStoresPage(pages['image stores viewer']);
  check('image stores: without the right to edit there is no button, no dialog, no data and no selection', [2, 0, 0, 0, false],
    [p.trs(named).length, p.$('.btn-actionbox').length, p.$('#imagestore-rename-modal').length, p.$('#' + named + ' tr[data-id]').length,
      p.api(named).init().select]);
  check('no error', [], p.errors);

  // ---------------------------------------------------- the installed software
  const software = 'host-installed-software-table';
  const remove = '#installed-software-remove';
  const confirmRemove = '#installed-software-removal-confirm';
  const removeModal = '#installed-software-removal';
  const picker = (id) => p.$('#installed-software-removal-package-' + id);
  const hint = (id) => picker(id).siblings('[role="status"]').text();
  const countText = () => p.$('#installed-software-removal-count').text();
  const pickersOf = 'getInstalledSoftwareRemoval';
  const programs = [[11, '7-Zip'], [12, 'VLC <b>'], [13, 'Driver']].map(([id, name]) => ({
    id, name, os: 'windows', version: '1', publisher: '', source: 'x', arch: '', installed: '', firstSeen: '', lastSeen: '',
  }));
  const choices = (suggested) => ({ choices: [
    { id: 5, name: 'Pack <i>', reason: null, suggested },
    { id: 6, name: 'Other', reason: 'It is disabled.', suggested: false },
    { id: 7, name: 'Third', reason: null, suggested: false },
  ] });
  const softwarePage = async (html) => {
    p = await load(html, { address: '?node=host&sub=edit&id=7' });
    // Only the Installed Software tab of the page is here.
    p.$.fn.inputmask = p.$.fn.select2 = p.$.fn.cron = function() { return this; };
    p.script('host/fog.host.edit.js');
    await settle(p.win);
    p.answer('getInstalledSoftware&', { draw: 1, recordsTotal: 3, recordsFiltered: 3, data: programs });
    await settle(p.win);
  };
  // Opens the dialog for the three rows and answers their pickers.
  const openAll = async (answers) => {
    await softwarePage(pages.software);
    p.pick(software, '7-Zip', 'VLC <b>', 'Driver');
    p.click(remove);
    answers.forEach((answer) => p.answer(pickersOf, answer));
  };
  await softwarePage(pages.software);
  check('software: no column and no button in a row', [9, 0], [p.heads(software).length, p.$('#' + software + ' tbody button').length]);
  check('software: one red button below the list, off with the hint', [['Remove'], true, true, first],
    [p.box(software).nextAll('.btn-actionbox').find('button').toArray().map((b) => p.$(b).text()), p.$(remove).is('.btn-danger.float-start')]
      .concat(p.button(remove)));
  check('software: a click on any cell selects the row', works(software), eachCell(software));
  p.pick(software, '7-Zip', 'VLC <b>', 'Driver');
  check('software: a selection turns the button on', [false, ''], p.button(remove));
  p.click(remove);
  check('the dialog has a line and a picker for each row', [true, ['7-Zip (windows)', 'VLC <b> (windows)', 'Driver (windows)'], [1, 1, 1], ['Software package']],
    [p.isShown(removeModal), p.$('#installed-software-removal-lines strong').toArray().map((b) => p.$(b).text()),
      [11, 12, 13].map((id) => picker(id).length), [p.$('label[for="installed-software-removal-package-11"]').text()]]);
  check('the first picker is asked for alone', [[{ row: 11 }], 1, true, 'FOG looks for the packages now.'],
    [p.to(pickersOf), p.open(pickersOf), p.button(confirmRemove)[0], countText()]);
  p.answer(pickersOf, choices(true));
  check('then the next one, and Remove stays off', [[{ row: 11 }, { row: 12 }], 1, true],
    [p.to(pickersOf), p.open(pickersOf), p.button(confirmRemove)[0]]);
  check('a picker: the suggested choice, and a refused one is off with its reason',
    ['5', 'Previously selected for this inventory name.', ['Select a software package', 'Pack <i>', 'Other — It is disabled.', 'Third'], [false, false, true, false]],
    [picker(11).val(), hint(11), p.items(picker(11)), picker(11).children().toArray().map((option) => option.disabled)]);
  p.answer(pickersOf, choices(true));
  p.answer(pickersOf, choices(false));
  check('two of three have a package', ['2 of 3 selected programs have a package. The others stay.', false], [countText(), p.button(confirmRemove)[0]]);
  p.pick(software, '7-Zip');
  p.click(confirmRemove);
  check('one request at a time, and the button of the list is off', [[{ row: 11, software: '5' }], true, true, true],
    [p.to('removeInstalledSoftware'), p.button(confirmRemove)[0], p.button(remove)[0], picker(11).prop('disabled')]);
  p.answer('removeInstalledSoftware', { msg: 'x' });
  p.answer('removeInstalledSoftware', { msg: 'x' });
  check('two requests, one message, the dialog closes and the list stays',
    [[{ row: 11, software: '5' }, { row: 12, software: '5' }], [['Remove Installed Software', 'Software removals scheduled: 2', 'success']], false, 1, 3],
    [p.to('removeInstalledSoftware'), p.notes, p.isShown(removeModal), p.to('getInstalledSoftware').length, p.trs(software).length]);

  await openAll([choices(true), choices(true), choices(false)]);
  picker(13).val('7').trigger('change');
  check('a choice made by hand counts', ['3 of 3 selected programs have a package.', ''], [countText(), hint(13)]);
  p.click(confirmRemove);
  p.answer('removeInstalledSoftware', {});
  p.refuse('removeInstalledSoftware', 409, 'Another entry wins.');
  p.answer('removeInstalledSoftware', {});
  check('and goes out too, after a refusal', [{ row: 11, software: '5' }, { row: 12, software: '5' }, { row: 13, software: '7' }],
    p.to('removeInstalledSoftware'));
  check('the refused line stays with the reason, and the others go',
    [true, ['VLC <b> (windows)'], 'Another entry wins.', '1 of 1 selected programs have a package.', false, false, 'Software removals scheduled: 2\nVLC <b> (windows): Another entry wins.'],
    [p.isShown(removeModal), p.$('#installed-software-removal-lines strong').toArray().map((b) => p.$(b).text()), hint(12), countText(),
      p.button(confirmRemove)[0], picker(12).prop('disabled'), p.notes[0][1]]);
  p.click(confirmRemove);
  check('and can be sent again', [4, { row: 12, software: '5' }], [p.to('removeInstalledSoftware').length, p.to('removeInstalledSoftware')[3]]);
  p.$(removeModal).modal('hide');
  p.answer('removeInstalledSoftware', {});
  check('no error', [], p.errors);

  await openAll([{ choices: [] }]);
  check('a line with no eligible package says so', ['No eligible software package is available.', true], [hint(11), picker(11).prop('disabled')]);
  p.refuse(pickersOf, 404, 'This record is closed.');
  check('a failed request shows the reason in its line, and the next one goes out', ['This record is closed.', 3, []],
    [hint(12), p.to(pickersOf).length, p.notes]);
  p.answer(pickersOf, choices(false));
  check('with no choice Remove is off', ['0 of 3 selected programs have a package. The others stay.', true], [countText(), p.button(confirmRemove)[0]]);

  await openAll([]);
  p.refuse(pickersOf, 500, 'Internal <b>.', { code: 'server.internal', instance: 'urn:fog:request:0123abcd0123abcd0123abcd0123abcd' });
  check('an internal error shows its reference (#4617)', 'Internal <b>.\nReference: 0123abcd0123abcd0123abcd0123abcd', hint(11));

  await openAll([choices(true)]);
  p.$(removeModal).modal('hide');
  p.answer(pickersOf, choices(true));
  check('closing the dialog stops the other pickers', [2, 0], [p.to(pickersOf).length, p.open(pickersOf)]);
  p.pick(software, '7-Zip', 'VLC <b>');
  p.click(remove);
  check('and the next dialog starts again', [{ row: 13 }, 1], [p.to(pickersOf)[2], p.items('#installed-software-removal-lines').length]);
  p.refuse(pickersOf, 0);
  check('a picker with no answer says so', [noAnswer, true], [hint(13), p.button(confirmRemove)[0]]);

  await softwarePage(pages['software viewer']);
  check('software: without the dialog there is no button and no selection', [0, 0, false],
    [p.$(removeModal).length, p.$('.btn-actionbox').length, p.api(software).init().select]);
  check('no error', [], p.errors);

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
