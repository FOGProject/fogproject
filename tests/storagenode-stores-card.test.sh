#!/bin/bash
#
# The "Image stores" card of the storage node page in the browser (#4177).
#
# This EXECUTES fog.storagenode.edit.js with the real fog.common.js, jQuery and
# Bootstrap on a DOM (jsdom), on the HTML that StorageNodeManagement draws. Only
# the server is a stand-in. It checks that:
#  - opening the tab or Refresh asks for the rows, one request at a time, and
#    never for a user who may only view the node;
#  - a NAS node, which has no table of pools, has the card too;
#  - after a failed request no old state and no old button stays;
#  - the button asks first, and Cancel posts nothing;
#  - the click posts the folder and the two IDs as the page showed them, also an
#    ID that reads as a number, and the list is read again after the answer.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node, php or jsdom missing the test FAILS if CI is
# set, and prints SKIP otherwise.
#
# Usage: sh tests/storagenode-stores-card.test.sh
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
FogTestHarness::boot('storagenode-stores-card');
FogTestHarness::fakeDb();
$user = (new \FOG\Items\User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_registry', null);
$call = static function (string $method, ...$arguments) {
    $method = new \ReflectionMethod(\FOG\Pages\StorageNodeManagement::class, $method);
    if (PHP_VERSION_ID < 80100) {
        $method->setAccessible(true);
    }
    return $method->invoke(null, ...$arguments);
};
/** A row of StoreStates::listing(). */
$store = static function (string $folder, string $label, string $record, string $live, bool $canRenew): array {
    return [
        'folder' => $folder, 'record' => $record, 'live' => $live, 'color' => 'warning', 'label' => $label,
        'texts' => ['One <b>sentence</b>.', 'Two.'], 'canRenew' => $canRenew
    ];
};
$out = [];
foreach (['all' => ['*'], 'edit' => ['storagenode.view', 'storagenode.edit'], 'view' => ['storagenode.view']] as $name => $perms) {
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    $out[$name] = $call('_storesCard');
}
FogTestHarness::setStatic('Authorization', '_permCache', [3 => ['*']]);
$out['rows'] = $call('_storeRows', [
    $store('/images', 'OK', str_repeat('a', 32), str_repeat('a', 32), false),
    // Both read as a number, and a number loses them.
    $store('/data/<b>two</b>', 'Another ID', '00000000000000000000000000000012', '12345678901234567890123456789012', true),
    $store('/data/three', 'ID lost', str_repeat('b', 32), '', true)
]);
$out['now'] = $call('_storeRows', [$store('/images', 'New', '', '', false)]);
while (ob_get_level()) {
    ob_end_clean();
}
echo json_encode($out);
PHPEOF

grep -q 'storagenode-stores-table' "$WORK/pages.json" || {
    echo "FAIL: StorageNodeManagement drew no card"
    cat "$WORK/errors"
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
const fogPage = require(ROOT + '/tests/lib/fog-page.js');
const pages = JSON.parse(fs.readFileSync(PAGES, 'utf8'));

let failures = 0;
function same(name, want, got) {
  if (JSON.stringify(want) === JSON.stringify(got)) {
    console.log('ok  ' + name);
  } else {
    console.log('FAIL: ' + name + ' (got ' + JSON.stringify(got) + ', want ' + JSON.stringify(want) + ')');
    failures++;
  }
}
// The page that open() made last.
let current;
const settle = function() { return fogPage.settle(current.win); };

/** The page for one user, with every request that it sends. There is no table
 *  of pools on it, as for a NAS node. */
function open(html, hash) {
  const dom = new jsdom.JSDOM('<!doctype html><body>'
    + '<ul class="nav nav-tabs"><li><a data-bs-toggle="tab" class="active" href="#storagenode-general">General</a></li>'
    + '<li><a data-bs-toggle="tab" href="#storagenode-pools">Storage Pools</a></li></ul>'
    + '<div class="tab-content"><div class="tab-pane active" id="storagenode-general"></div>'
    + '<div class="tab-pane" id="storagenode-pools">' + html + '</div></div></body>', {
    runScripts: 'outside-only',
    pretendToBeVisual: true,
    url: 'https://fog.example/fog/management/index.php?node=storagenode&sub=edit&id=7' + (hash || '')
  });
  const win = dom.window;
  win.Pace = {track: function(fn) { fn(); }, ignore: function(fn) { fn(); }};
  const run = function(rel) {
    win.eval(fs.readFileSync(path.join(JSDIR, rel), 'utf8'));
  };
  ['jquery.min.js', 'bootstrap5.bundle.min.js', 'moment.min.js', 'datatables.min.js', 'dataTables.dateTime.min.js',
    'fog/fog.conditional.fields.js', 'fog/fog.common.js'].forEach(run);
  const $ = win.$;
  const page = {win: win, $: $, sent: [], toasts: []};
  $.fx.off = true;
  $.registerGeneralTab = function() {};
  $.notifyFromAPI = function(answer, jqXHR) { page.toasts.push([jqXHR.status, answer]); };
  $.ajaxTransport('+*', function(opts) {
    return {
      send: function(headers, complete) {
        const sub = (/sub=(\w+)/.exec(opts.url) || [])[1];
        if (!/^store/.test(sub || '')) {
          complete(200, 'x', {text: '{}'}, 'Content-Type: application/json');
          return;
        }
        page.sent.push({
          sub: sub, type: opts.type, id: (/[?&]id=(\d+)/.exec(opts.url) || [])[1],
          data: Object.fromEntries(new URLSearchParams(opts.data || '')),
          reply: function(status, answer) {
            complete(status, 'x', {text: JSON.stringify(answer)}, 'Content-Type: application/json');
          }
        });
      },
      abort: function() {}
    };
  });
  run('fog/storagenode/fog.storagenode.edit.js');
  page.labels = function() {
    return $('#storagenode-stores-table tbody .badge').toArray().map(function(badge) { return $(badge).text(); });
  };
  page.status = function() { return $('#storagenode-stores-status').text(); };
  page.last = function() { return page.sent[page.sent.length - 1]; };
  page.subs = function() { return page.sent.map(function(request) { return request.sub; }); };
  // A real click: jQuery's trigger() also runs the handlers of a button that is off.
  page.click = function(sel) { $(sel)[0].click(); };
  page.isOpen = function() { return $('#storagenode-store-modal').hasClass('show'); };
  page.isOff = function(sel) { return $(sel).prop('disabled'); };
  current = page;
  return page;
}

(async function() {
  const tabLink = 'a[href="#storagenode-pools"]';
  const refresh = '#storagenode-stores-refresh';
  const renew = '#storagenode-store-renew';

  // ------------------------------------------------------------------ the rows
  let p = open(pages.all);
  await settle();
  same('nothing is asked before the tab opens', 0, p.sent.length);
  p.$(tabLink).tab('show');
  await settle();
  same('opening the tab asks for the rows, with the node only', [1, 'storestate', 'POST', '7', {}],
    [p.sent.length, p.last().sub, p.last().type, p.last().id, p.last().data]);
  same('it says that FOG reads, and Refresh is off', ['FOG reads the folders now.', true], [p.status(), p.isOff(refresh)]);
  p.$(refresh).prop('disabled', false).trigger('click');
  same('a second request does not start', 1, p.sent.length);
  p.last().reply(200, {rows: pages.rows});
  await settle();
  same('the rows are drawn, and the status is empty', [['OK', 'Another ID', 'ID lost'], '', false, 0],
    [p.labels(), p.status(), p.isOff(refresh), p.toasts.length]);
  same('only the two that a person can solve have the button', 2, p.$('.storagenode-store-new').length);
  same('a tag is text', [0, true], [p.$('#storagenode-stores-table b').length, p.$('#storagenode-stores-table').text().includes('/data/<b>two</b>')]);
  p.click(refresh);
  same('Refresh asks again, and an old button is off meanwhile', [2, true], [p.sent.length, p.isOff('.storagenode-store-new')]);
  p.last().reply(500, {error: 'broken'});
  await settle();
  same('after a failed request no old state stays, and there is a toast', [[], 'The server gave no answer.', false, [[500, {error: 'broken'}]]],
    [p.labels(), p.status(), p.isOff(refresh), p.toasts]);

  p = open(pages.all, '#storagenode-pools');
  await settle();
  same('the hash of a reload opens the tab, which asks for the rows', ['storestate'], p.subs());
  p.$.xhrPool.abortAll();
  await settle();
  same('a request that a click on a link ends gives no toast, and Refresh works', [0, false], [p.toasts.length, p.isOff(refresh)]);

  p = open(pages.view, '#storagenode-pools');
  await settle();
  same('view only: nothing is asked', 0, p.sent.length);
  p = open(pages.edit, '#storagenode-pools');
  await settle();
  same('storagenode.edit: the rows are asked for, and there is no dialog', [['storestate'], 0], [p.subs(), p.$('#storagenode-store-modal').length]);

  // ----------------------------------------------------------------- the button
  p = open(pages.all, '#storagenode-pools');
  await settle();
  p.last().reply(200, {rows: pages.rows});
  await settle();
  p.click('.storagenode-store-new');
  await settle();
  same('the button asks first, and names the folder', [true, '/data/<b>two</b>', ['storestate']],
    [p.isOpen(), p.$('#storagenode-store-folder').text(), p.subs()]);
  p.click('#storagenode-store-modal [data-bs-dismiss="modal"]');
  await settle();
  same('Cancel posts nothing', [false, ['storestate']], [p.isOpen(), p.subs()]);
  p.click('.storagenode-store-new');
  await settle();
  p.click(renew);
  same('the click posts what the page showed', ['storenew', 'POST', '7', {
    folder: '/data/<b>two</b>', record: '00000000000000000000000000000012', live: '12345678901234567890123456789012'
  }], [p.last().sub, p.last().type, p.last().id, p.last().data]);
  p.click(renew);
  same('once', ['storestate', 'storenew'], p.subs());
  same('the button of the dialog is off meanwhile', true, p.isOff(renew));
  p.last().reply(200, {title: 'x', msg: 'y'});
  await settle();
  same('then the dialog closes, there is a toast, and the rows are read again', [false, [[200, {title: 'x', msg: 'y'}]], ['storestate', 'storenew', 'storestate']],
    [p.isOpen(), p.toasts, p.subs()]);
  p.last().reply(200, {rows: pages.now});
  await settle();
  same('and drawn', ['New'], p.labels());

  p.click(refresh);
  p.last().reply(200, {rows: pages.rows});
  await settle();
  p.$('.storagenode-store-new').last()[0].click();
  await settle();
  same('the dialog works again, for the other folder', [true, '/data/three', false], [p.isOpen(), p.$('#storagenode-store-folder').text(), p.isOff(renew)]);
  p.click(renew);
  same('a folder with no ID posts an empty one', {folder: '/data/three', record: 'b'.repeat(32), live: ''}, p.last().data);
  p.last().reply(409, {error: 'changed'});
  await settle();
  same('a refusal has its toast, and the rows are read again', [false, [409, {error: 'changed'}], 'storestate'],
    [p.isOpen(), p.toasts[p.toasts.length - 1], p.last().sub]);

  if (failures) {
    console.log(failures + ' failed');
    process.exit(1);
  }
  console.log('all passed');
  process.exit(0);
})().catch(function(e) {
  console.log('FAIL: ' + (e && e.stack || e));
  process.exit(1);
});
NODEEOF
