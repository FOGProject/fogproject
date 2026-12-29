#!/bin/bash
#
# The table of the network interfaces of a storage node in the browser (#4225).
#
# This EXECUTES fog.hwinfo.list.js with the real fog.common.js, jQuery and
# DataTables on a DOM (jsdom), on the HTML that ServerInfo draws. Only the node
# and the saved layout are stand-ins. It checks that:
#  - each interface has a row, in the order of the node, also eth0.10 and
#    veth1@if2;
#  - Received and Sent sort by bytes, and Errors and Dropped by number;
#  - a MAC has its vendor icon, and an interface with no MAC has an empty cell;
#  - an empty table says so;
#  - the toolbar has no Refresh and nothing that selects;
#  - the columns are sized when the tab opens;
#  - what the node sends is text in the cells and in the search;
#  - the script does nothing on a page with no table.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node, php or jsdom missing the test FAILS if CI is
# set, and prints SKIP otherwise.
#
# Usage: bash tests/server-info-page-js.test.sh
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

FOG_TEST_ROOT="$ROOT" php >"$WORK/pages.json" 2>"$WORK/errors" <<'PHPEOF'
<?php
require_once getenv('FOG_TEST_ROOT') . '/tests/lib/fog-test-harness.php';
FogTestHarness::boot('server-info-page-js');
FogTestHarness::fakeDb();
FogTestHarness::setStatic('FOGBase', 'httpproto', 'https');
FogTestHarness::setStatic('MACAddress', '_vendorCache', ['00-11-22' => 'A "quoted" <b>vendor</b>', '66-77-88' => '']);

class SijServerInfo extends \FOG\Pages\ServerInfo
{
    public function __construct(\FOG\Items\StorageNode $node)
    {
        parent::__construct();
        $this->obj = $node;
    }
}

$draw = static function (array $nics): string {
    FogTestHarness::setStatic('FOGBase', 'FOGURLRequests', new class ((string)json_encode(['nic' => $nics])) {
        private $_answer;
        public function __construct(string $answer)
        {
            $this->_answer = $answer;
        }
        public function process($url)
        {
            return [$this->_answer];
        }
        public function isAvailable($urls)
        {
            return [true];
        }
    });
    $node = new \FOG\Items\StorageNode();
    $fields = [
        'id' => 7, 'name' => 'node1', 'ip' => '192.0.2.1', 'webroot' => '/fog/', 'storagegroupID' => 1,
        'path' => '/images', 'ftppath' => '/images', 'user' => 'u', 'pass' => 'p', 'online' => true
    ];
    foreach ($fields as $key => $value) {
        $node->set($key, $value);
    }
    ob_start();
    (new SijServerInfo($node))->index();
    return (string)ob_get_clean();
};
$raw = '&<img src=x>';
$out = [
    // As text, 1.00 GiB is before 2.00 MiB, and that is before 900.00 KiB.
    // As text, 10 is before 9.
    'normal' => $draw([
        'veth1@if2' => 'veth1@if2$$2097152$$1073741824$$10$$9$$66:77:88:00:00:01',
        'eth0' => 'eth0$$1073741824$$921600$$9$$100$$00:11:22:33:44:55',
        'eth0.10' => 'eth0.10$$921600$$2097152$$100$$10'
    ]),
    'none' => $draw([]),
    'hostile' => $draw(['x' => implode('$$', ["name$raw", "rx$raw", "tx$raw", "errs$raw", "drop$raw", "mac$raw"])])
];
while (ob_get_level()) {
    ob_end_clean();
}
echo json_encode($out);
FogTestHarness::markVerdict();
PHPEOF

grep -q 'hwinfo-nic-table' "$WORK/pages.json" || {
    echo "FAIL: ServerInfo drew no table"
    cat "$WORK/errors"
    exit 1
}

node - "$ROOT" "$WORK/pages.json" <<'NODEEOF'
const fs = require('fs');
const path = require('path');
const [ROOT, PAGES] = process.argv.slice(2);
const fogPage = require(ROOT + '/tests/lib/fog-page.js');
const check = fogPage.check;
const pages = JSON.parse(fs.readFileSync(PAGES, 'utf8'));
const script = fs.readFileSync(path.join(ROOT, 'packages/web/management/js/fog/hwinfo/fog.hwinfo.list.js'), 'utf8');
const names = ['Interface', 'MAC Address', 'Received', 'Sent', 'Errors', 'Dropped'];

/** The page with this HTML, after the script ran. */
async function open(html) {
  const win = fogPage.open(html, {address: '?node=storagenode&sub=edit&id=7', tables: true});
  const $ = win.$;
  const page = {win: win, $: $};
  // The saved layout: there is none.
  $.ajaxTransport('+*', function() {
    return {
      send: function(headers, complete) {
        complete(200, 'x', {text: '{}'}, 'Content-Type: application/json');
      },
      abort: function() {}
    };
  });
  win.eval(script);
  await fogPage.settle(win);
  page.rows = function() {
    return $('#hwinfo-nic-table tbody tr').toArray().map(function(tr) {
      return $(tr).find('td').toArray().map(function(td) { return $(td).text().trim(); });
    });
  };
  page.first = function() { return page.rows().map(function(row) { return row[0]; }); };
  page.sort = async function(name) {
    // A scrolling table shows its heads in a copy.
    $('.dt-container thead th').filter(function() { return $(this).text().trim() === name; })[0].click();
    await fogPage.settle(win);
  };
  page.table = function() { return $('#hwinfo-nic-table').DataTable(); };
  return page;
}

(async function() {
  let p = await open(pages.normal);
  check('a row for each interface, in the order of the node', [
    ['veth1@if2', '66:77:88:00:00:01', '2.00 MiB', '1.00 GiB', '10', '9'],
    ['eth0', '00:11:22:33:44:55', '1.00 GiB', '900.00 KiB', '9', '100'],
    ['eth0.10', '', '900.00 KiB', '2.00 MiB', '100', '10']
  ], p.rows());
  const smallFirst = {
    Interface: ['eth0', 'eth0.10', 'veth1@if2'],
    Received: ['eth0.10', 'veth1@if2', 'eth0'],
    Sent: ['eth0', 'eth0.10', 'veth1@if2'],
    Errors: ['eth0', 'veth1@if2', 'eth0.10'],
    Dropped: ['veth1@if2', 'eth0.10', 'eth0']
  };
  for (const name of Object.keys(smallFirst)) {
    await p.sort(name);
    check(name + ' sorts, smallest first', smallFirst[name], p.first());
    await p.sort(name);
    check(name + ' sorts, largest first', smallFirst[name].slice().reverse(), p.first());
  }

  const icons = p.$('#hwinfo-nic-table .mac-vendor-icon');
  check('one MAC has a known vendor, and its icon has the name in the tooltip',
    [1, '00:11:22:33:44:55', 'A "quoted" <b>vendor</b>'],
    [icons.length, icons.closest('td').text().trim(), icons.attr('title') || icons.attr('data-bs-original-title')]);

  const toolbar = p.$('.fog-dt-toolbar .dt-button, .fog-dt-toolbar .btn').toArray().map(function(b) { return p.$(b).text().trim(); });
  check('the toolbar stays, with no Refresh and nothing that selects', [true, []],
    [toolbar.includes('Column Visibility'), toolbar.filter(function(text) { return /Refresh|Select/.test(text); })]);
  check('no row of buttons below the table', 0, p.$('.btn-actionbox').length);
  check('a row cannot be selected', false, p.table().init().select);

  // jsdom has no layout. An open tab gives each element a box, and the heads
  // are still as narrow as they were in the hidden tab.
  let sized = 0;
  p.$('#hwinfo-nic-table').on('column-sizing.dt', function() { sized++; });
  p.$(p.win.document).trigger('shown.bs.tab');
  await fogPage.settle(p.win);
  check('a table that is still hidden is left alone', 0, sized);
  p.win.Element.prototype.getClientRects = function() { return [{}]; };
  p.win.Element.prototype.getBoundingClientRect = function() {
    return {top: 0, bottom: 0, left: 0, right: 0, height: 0, width: this.closest('.dt-scroll-head') ? 0 : 900};
  };
  p.$(p.win.document).trigger('shown.bs.tab');
  await fogPage.settle(p.win);
  check('the columns are sized again when the tab opens', true, sized > 0);

  p = await open(pages.none);
  check('no interface: the table says so', [['This server reported no network interfaces.']], p.rows());

  // The markup is text: in the cells, and in what the search reads as HTML.
  p = await open(pages.hostile);
  const raw = '&<img src=x>';
  check('what the node sends is text', [['name', 'mac', 'rx', 'tx', 'errs', 'drop'].map(function(key) { return key + raw; })], p.rows());
  check('and no element', 0, p.$('.dt-container img').length);
  check('the search gets it escaped', [],
    p.table().cells().render('filter').toArray().filter(function(text) { return text.includes('<'); }));
  p.table().search('name&<img').draw();
  check('and finds it', 1, p.table().rows({search: 'applied'}).count());
  check('the Filter button compares the plain text', names.map(function(name, i) { return ['name', 'mac', 'rx', 'tx', 'errs', 'drop'][i] + raw; }),
    p.table().cells().render('plain').toArray());

  p = await open('<table id="other"><thead><tr><th>x</th></tr></thead></table>');
  check('a page with no such table stays as it is', [0, 1], [p.$('.dt-container').length, p.$('#other').length]);

  fogPage.finish();
})();
NODEEOF
