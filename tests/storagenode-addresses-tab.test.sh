#!/bin/bash
#
# The Addresses tab of the storage node page in the browser (#4200).
#
# This EXECUTES fog.storagenode.edit.js with the real fog.common.js, jQuery,
# DataTables and Bootstrap on a DOM (jsdom), on the HTML that
# StorageNodeManagement draws. Only the server is a stand-in. It checks that:
#  - the card holds the table and its buttons, and the fields are in a dialog;
#  - Add and Remove change the table with no page load;
#  - a refused address keeps the dialog and the typed text, and shows the reason;
#  - Remove asks first, and a closed dialog posts nothing;
#  - a user without full access sees the rows, with no ticks and no buttons;
#  - an interface with a tag is text.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node, php or jsdom missing the test FAILS if CI is
# set, and prints SKIP otherwise.
#
# Usage: sh tests/storagenode-addresses-tab.test.sh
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
FogTestHarness::boot('storagenode-addresses-tab');
FogTestHarness::fakeDb();
$user = (new \FOG\Items\User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_registry', null);
$GLOBALS['node'] = 'storagenode';
$GLOBALS['sub'] = 'edit';
$ref = new \ReflectionClass(\FOG\Pages\StorageNodeManagement::class);
$out = [];
foreach (['all' => ['*'], 'edit' => ['storagenode.view', 'storagenode.edit'], 'view' => ['storagenode.view']] as $name => $perms) {
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    $page = $ref->newInstanceWithoutConstructor();
    $obj = $ref->getProperty('obj');
    if (PHP_VERSION_ID < 80100) {
        $obj->setAccessible(true);
    }
    $obj->setValue($page, (new \FOG\Items\StorageNode())->set('id', 7)->set('name', 'n7'));
    ob_start();
    $page->storagenodeAddresses();
    $out[$name] = (string)ob_get_clean();
}
while (ob_get_level()) {
    ob_end_clean();
}
echo json_encode($out);
PHPEOF

grep -q 'storagenode-addresses-table' "$WORK/pages.json" || {
    echo "FAIL: StorageNodeManagement drew no table #storagenode-addresses-table"
    cat "$WORK/errors"
    exit 1
}

node - "$ROOT" "$WORK/pages.json" <<'NODEEOF'
const fs = require('fs');
const [ROOT, PAGES] = process.argv.slice(2);
const {open: openPage, check, finish} = require(ROOT + '/tests/lib/fog-page.js');
const js = ROOT + '/packages/web/management/js/';
const pages = JSON.parse(fs.readFileSync(PAGES, 'utf8'));
const wait = function(ms) {
  return new Promise(function(done) { setTimeout(done, ms); });
};
// Also until no dialog opens or closes: Bootstrap drops a hide() before that.
const settle = async function(page) {
  const fades = function() {
    return page.$('.modal').toArray().some(function(el) {
      const modal = page.win.bootstrap.Modal.getInstance(el);
      return modal && modal._isTransitioning;
    });
  };
  await wait(30);
  for (let i = 0; i < 500 && fades(); i++) {
    await wait(10);
  }
};

/** The page for one user. The stand-in server lists `rows`; a post waits for its reply. */
function open(html, rows) {
  const win = openPage('<div class="tab-content"><div class="tab-pane active" id="storagenode-addresses">' + html + '</div></div>',
    {address: '?node=storagenode&sub=edit&id=7', tables: true});
  const page = {win: win, rows: rows, lists: [], posts: [], toasts: [], reloads: 0};
  const run = function(rel) { win.eval(fs.readFileSync(js + rel, 'utf8')); };
  run('bootstrap5.bundle.min.js');
  win.Pace = {track: function(fn) { fn(); }, ignore: function(fn) { fn(); }};
  const $ = page.$ = win.$;
  $.fx.off = true;
  $.registerGeneralTab = function() {};
  $.reloadKeepingToasts = function() { page.reloads++; };
  $.notifyFromAPI = function(answer, jqXHR) { page.toasts.push([jqXHR.status, answer]); };
  $.ajaxTransport('+*', function(opts) {
    return {
      send: function(headers, complete) {
        const reply = function(status, answer) {
          complete(status, 'x', {text: JSON.stringify(answer)}, 'Content-Type: application/json');
        };
        if (/sub=getAddressList/.test(opts.url)) {
          page.lists.push([opts.type, (/[?&]id=(\d+)/.exec(opts.url) || [])[1]]);
          reply(200, {data: page.rows});
        } else if (/tab=storagenode-addresses/.test(opts.url)) {
          page.posts.push({
            url: opts.url, type: opts.type, reply: reply,
            data: Array.from(typeof opts.data === 'string' ? new URLSearchParams(opts.data) : opts.data)
          });
        } else {
          reply(200, {});
        }
      },
      abort: function() {}
    };
  });
  run('fog/storagenode/fog.storagenode.edit.js');
  page.cells = function() {
    return $('#storagenode-addresses-table tbody tr').toArray().map(function(tr) {
      return $(tr).children().toArray().map(function(td) { return $(td).text(); });
    });
  };
  page.click = function(sel) { $(sel)[0].click(); };
  page.tick = function(at) { $('#storagenode-addresses-table tbody tr').eq(at).children().first().trigger('click'); };
  page.isOff = function(sel) { return $(sel).prop('disabled'); };
  page.isOpen = function(sel) { return $(sel).hasClass('show'); };
  page.last = function() { return page.posts[page.posts.length - 1]; };
  return page;
}

const six = {id: 1, address: '2001:db8::10', family: 'IPv6', interface: '<b>eth0</b>'};
const four = {id: 2, address: '192.0.2.77', family: 'IPv4', interface: ''};
const url = '../management/index.php?node=storagenode&sub=edit&id=7&tab=storagenode-addresses';
const add = '#storagenode-addresses-add';
const remove = '#storagenode-addresses-remove';
const addModal = '#storagenode-address-add-modal';
const removeModal = '#storagenode-address-remove-modal';
const send = '#storagenode-address-add-send';

(async function() {
  // ------------------------------------------------------------------ the table
  const plain = openPage(pages.all).$;
  check('the card has no field, and the dialog has both', [1, 0, ['addressaction', 'address', 'interface']], [
    plain('.card').length, plain('.card').find('input, select, textarea').length,
    plain(addModal + ' form').find('input').toArray().map(function(input) { return input.name; })
  ]);
  check('the help text is in the dialog, above the fields', [0, true], [
    plain('.card .form-text').length, plain(addModal + ' .form-text').next().find('input').length > 0
  ]);

  let p = open(pages.all, [six]);
  await settle(p);
  check('the rows come from the list of this node', [['GET', '7']], p.lists);
  check('a row has the address, the family and the interface as text', [['2001:db8::10', 'IPv6', '<b>eth0</b>']], p.cells());
  check('no tag got into the table', 0, p.$('#storagenode-addresses-table tbody b').length);
  check('it is a DataTable with its search', 1, p.$('.card .dt-search input').length);

  // ------------------------------------------------------------------------ Add
  p.click(add);
  await settle(p);
  check('Add address opens the dialog', true, p.isOpen(addModal));
  p.$('#nodeaddress').val('example.com');
  p.$('#nodeaddressinterface').val('eth9');
  p.click(send);
  p.click(send);
  check('Add posts once, to the tab of today', [1, 'POST', url], [p.posts.length, p.last().type.toUpperCase(), p.last().url]);
  check('with the action and both fields', [['addressaction', 'add'], ['address', 'example.com'], ['interface', 'eth9']], p.last().data);
  check('Add is off meanwhile', true, p.isOff(send));
  const reason = {error: 'This is no IP address', title: 'Storage Node Update Fail'};
  p.last().reply(400, reason);
  await settle(p);
  check('a refusal keeps the dialog and the text', [true, 'example.com', 'eth9', false], [
    p.isOpen(addModal), p.$('#nodeaddress').val(), p.$('#nodeaddressinterface').val(), p.isOff(send)
  ]);
  check('and shows the reason', [[400, reason]], p.toasts);
  check('and the table does not load again', 1, p.lists.length);
  p.$('#nodeaddress').val('192.0.2.77');
  p.click(send);
  p.rows = [six, four];
  p.last().reply(202, {msg: 'ok'});
  await settle(p);
  check('after a success the dialog closes', false, p.isOpen(addModal));
  check('and the table has the new row, with no page load', [2, 2, ['192.0.2.77', 'IPv4', ''], 0], [
    p.lists.length, p.cells().length, p.cells()[0], p.reloads
  ]);
  p.click(add);
  await settle(p);
  check('the dialog opens empty', ['', ''], [p.$('#nodeaddress').val(), p.$('#nodeaddressinterface').val()]);

  // --------------------------------------------------------------------- Remove
  p = open(pages.all, [six, four]);
  await settle(p);
  check('Remove is off with no ticked row', true, p.isOff(remove));
  p.tick(0);
  check('and on with one', false, p.isOff(remove));
  p.click(remove);
  await settle(p);
  check('Remove asks first, with the number of rows', [true, 'Remove 1 selected', 0], [
    p.isOpen(removeModal), p.$('#storagenode-address-remove-confirm').text(), p.posts.length
  ]);
  p.$(removeModal).modal('hide');
  await settle(p);
  check('a closed dialog posts nothing', [false, 0], [p.isOpen(removeModal), p.posts.length]);
  p.click(remove);
  await settle(p);
  p.click('#storagenode-address-remove-confirm');
  p.click('#storagenode-address-remove-confirm');
  check('Remove posts the ticked row once, to the same tab', [1, url, [['addressaction', 'remove'], ['removeaddresses[]', '2']]],
    [p.posts.length, p.last().url, p.last().data]);
  p.last().reply(500, reason);
  await settle(p);
  check('a failed removal closes the dialog, shows the reason and keeps the rows', [false, [[500, reason]], 2], [
    p.isOpen(removeModal), p.toasts, p.cells().length
  ]);
  p.click(remove);
  await settle(p);
  p.click('#storagenode-address-remove-confirm');
  p.rows = [];
  p.last().reply(202, {msg: 'ok'});
  await settle(p);
  check('after a removal the dialog closes, and the table loads with no page load', [false, 2, 0, true], [
    p.isOpen(removeModal), p.lists.length, p.reloads, p.isOff(remove)
  ]);
  check('with no address the table shows the text of DataTables', [['No data available in table']], p.cells());

  // ------------------------------------------------------------- no full access
  for (const name of ['edit', 'view']) {
    p = open(pages[name], [six]);
    await settle(p);
    check(name + ': the rows, no form, no dialog and no row of buttons', [1, 0, 0, 0], [
      p.cells().length, p.$('form').length, p.$('.modal').length, p.$('.btn-actionbox').length
    ]);
    p.tick(0);
    check(name + ': no row can be ticked', 0, p.$('tr.selected').length);
    const toolbar = p.$('.fog-dt-toolbar').text();
    check(name + ': the toolbar stays, without Select All and Deselect All', [true, false], [
      toolbar.includes('Column Visibility'), toolbar.includes('elect All')
    ]);
  }
  finish();
}()).catch(function(e) {
  console.log('FAIL: ' + (e && e.stack || e));
  process.exit(1);
});
NODEEOF
