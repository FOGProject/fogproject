#!/bin/bash
#
# The Storage Pools tab of the storage node page in the browser (#4096).
#
# This EXECUTES fog.storagenode.edit.js with the real fog.common.js, jQuery,
# DataTables and Bootstrap on a DOM (jsdom), on the HTML that
# StorageNodeManagement draws. Only the server is a stand-in. It checks that:
#  - the rows show at once, and opening the tab or Refresh asks for the state,
#    one request at a time, and never for a user who may only view the node;
#  - after a failed request the rows stay and the state is Unknown;
#  - Add is off until a check passed for the text that is in the field;
#  - each user gets the ticks and the buttons that they may use, and Edit
#    selected is on for exactly one ticked row;
#  - Space, Images and Minimum free space sort by number;
#  - an answer keeps the ticked rows, the sort and the search, also when it
#    comes before the saved layout of the table;
#  - Edit posts only what the user changed;
#  - Remove selected removes the ticked pools one at a time, and a refusal shows
#    its reason and its path in the modal;
#  - a path, a mount folder or a problem with a tag is text.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node, php or jsdom missing the test FAILS if CI is
# set, and prints SKIP otherwise.
#
# Usage: sh tests/storagenode-pools-tab.test.sh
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
FogTestHarness::boot('storagenode-pools-tab');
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
/** A row of StoragePools::listing(). */
$pool = static function (?int $id, string $path, string $key, array $more = []): array {
    return $more + [
        'id' => $id, 'nodeID' => 7, 'path' => $path, 'ftppath' => $path, 'own' => '/images' === $path,
        'filesystemUUID' => 'abcd-1234', 'default' => false, 'enabled' => 'disabled' !== $key, 'minFree' => 0,
        'images' => 3, 'generations' => 0,
        'state' => ['key' => $key, 'why' => null, 'problem' => null, 'at' => 1700000000, 'total' => 1000, 'used' => 300, 'free' => 700, 'exported' => true]
    ];
};
$pools = [
    $pool(null, '/images', 'ready', ['default' => true]),
    $pool(2, '/data/<b>two</b>', 'ready', ['minFree' => 50 * 1024 ** 3, 'generations' => 2]),
    $pool(3, '/data/three', 'disabled'),
    $pool(4, '/data/four', 'ready')
];
$now = $pools;
$now[3] = $pool(4, '/data/four', 'notexported');
unset($now[2]);
$out = [];
foreach (['all' => ['*'], 'edit' => ['storagenode.view', 'storagenode.edit'], 'view' => ['storagenode.view']] as $name => $perms) {
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    $out[$name] = $call('_poolsCard', $pools, 'fogproject');
}
$out['now'] = $call('_poolsView', $now, 'fogproject', true);
// As text, 1000 is before 50, and 50 before 9.
$sized = static function (int $id, string $path, ?int $size) use ($pool): array {
    $row = $pool($id, $path, null === $size ? 'unknown' : 'ready', ['images' => (int)$size, 'minFree' => (int)$size * 1024 ** 3]);
    $row['state'] = array_merge($row['state'], null === $size ? ['total' => null, 'used' => null, 'free' => null] : ['free' => $size * 1024 ** 3]);
    return $row;
};
FogTestHarness::setStatic('Authorization', '_permCache', [3 => ['*']]);
$out['sort'] = $call('_poolsCard', [
    $sized(2, '/p/50', 50), $sized(3, '/p/1000', 1000), $sized(4, '/p/none', null), $sized(5, '/p/9', 9)
], 'fogproject');
while (ob_get_level()) {
    ob_end_clean();
}
echo json_encode($out);
PHPEOF

grep -q 'storagenode-pools-table' "$WORK/pages.json" || {
    echo "FAIL: StorageNodeManagement drew no tab"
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
// The page that open() made last.
let current;
const settle = function() { return fogPage.settle(current.win); };

/** The page for one user, with every request that it sends. holdLayout keeps
 *  the answer for the saved layout of the table back: see page.layout. */
function open(html, hash, holdLayout) {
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
  const page = {win: win, $: $, sent: [], toasts: [], reloads: []};
  $.fx.off = true;
  $.registerGeneralTab = function() {};
  $.reloadKeepingToasts = function() { page.reloads.push(win.location.hash); };
  $.notifyFromAPI = function(answer, jqXHR) { page.toasts.push([jqXHR.status, answer]); };
  $.ajaxTransport('+*', function(opts) {
    return {
      send: function(headers, complete) {
        const sub = (/sub=(\w+)/.exec(opts.url) || [])[1];
        if (holdLayout && opts.url.includes('storagenode-pools-table')) {
          page.layout = function() { complete(200, 'x', {text: '{}'}, 'Content-Type: application/json'); };
          return;
        }
        if (!/^pool/.test(sub || '')) {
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
  page.rows = function() {
    return $('#storagenode-pools-table tbody tr').toArray();
  };
  page.states = function() {
    return page.rows().map(function(tr) { return $(tr).find('.badge').first().text(); });
  };
  page.paths = function() {
    return page.rows().map(function(tr) { return $(tr).find('td:not(.noVis)').first().contents().first().text(); });
  };
  page.table = function() { return $('#storagenode-pools-table').DataTable(); };
  page.ticked = function() { return page.table().rows({selected: true}).data().toArray().map(function(row) { return row.id; }); };
  page.toolbar = function() {
    return $('.fog-dt-toolbar .dt-button, .fog-dt-toolbar .btn').toArray().map(function(b) { return $(b).text().trim(); });
  };
  page.last = function() { return page.sent[page.sent.length - 1]; };
  // A real click: jQuery's trigger() also runs the handlers of a button that is off.
  page.click = function(sel) { $(sel)[0].click(); };
  page.type = function(sel, text) { $(sel).val(text).trigger('input'); };
  page.tick = function(at) { $(page.rows()[at]).find('td').first().trigger('click'); };
  page.shows = function(sel) { return $(sel).closest('.d-none').length === 0; };
  page.isOff = function(sel) { return $(sel).prop('disabled'); };
  current = page;
  return page;
}

(async function() {
  const tabLink = 'a[href="#storagenode-pools"]';

  // ----------------------------------------------------- the table and the state
  let p = open(pages.all);
  await settle();
  same('the rows show at once, the default first', ['Ready', 'Ready', 'Disabled', 'Ready'], p.states());
  check('with the time', /^Read at /.test(p.$('#storagenode-pools-at').text()), p.$('#storagenode-pools-at').text());
  same('nothing is asked before the tab opens', 0, p.sent.length);
  check('a path with a tag is text', p.$(p.rows()[1]).text().includes('/data/<b>two</b>') && !p.$('#storagenode-pools-table b').length);
  same('the images, and the generations when there are any', ['3', '32 generations'],
    [p.$(p.rows()[0]).find('td').eq(3).text(), p.$(p.rows()[1]).find('td').eq(3).text()]);
  const second = p.$('#storagenode-pools-card').next();
  same('the commands are in a card of their own, below the pools', ['storagenode-pools-node', true, 'Commands to run on the node', 0],
    [second.attr('id'), second.hasClass('card'), second.find('.card-header').text(), p.$('details').length]);
  same('no row has a checkbox or a button', 0, p.$('#storagenode-pools-table').find('.select-checkbox, button').length);
  same('the own folder with no record says where to change it, and the others say nothing', [true, 3],
    [/General tab/.test(p.rows()[0].title), p.$('#storagenode-pools-table tbody tr:not([title])').length]);
  for (let cell = 0; cell < 6; cell++) {
    p.$(p.rows()[1]).find('td').eq(cell).trigger('click');
    same('a click on cell ' + cell + ' selects the row', [true, false],
      [p.$(p.rows()[1]).hasClass('selected'), p.isOff('#storagenode-pools-remove')]);
    p.table().rows().deselect();
  }
  p.tick(0);
  same('a click on the own folder selects nothing', 0, p.$('#storagenode-pools-table tr.selected').length);
  same('the table has its search and its count line, and no pages', [1, 1, 0],
    ['.dt-search input', '.dt-info', '.dt-paging'].map(function(sel) { return p.$('#storagenode-pools-card ' + sel).length; }));
  check('and no Refresh of its own, because the rows do not come from ajax', p.toolbar().includes('Select All') && !p.toolbar().includes('Refresh'), p.toolbar());
  same('the table is in its own scroll box, and no other', [1, 0], ['.dt-scroll-body', '.table-responsive'].map(function(sel) {
    return p.$('#storagenode-pools-table').closest(sel).length;
  }));
  same('the row of buttons is right after the table', 1, p.$('#storagenode-pools-table').closest('.dt-container').nextAll('.btn-actionbox').length);
  check('Remove selected is off', p.isOff('#storagenode-pools-remove'));
  p.tick(0);
  check('a click on the own folder ticks nothing', p.isOff('#storagenode-pools-remove'));
  const off = function() { return [p.isOff('#storagenode-pools-remove'), p.isOff('#storagenode-pools-edit')]; };
  same('with no row ticked, Remove and Edit are off', [true, true], off());
  await settle();
  same('and Edit says why', 'Select one row', p.$('#storagenode-pools-edit').attr('title'));
  p.tick(1);
  same('one ticked row turns both on', [false, false], off());
  p.tick(3);
  same('with two, Edit is off', [false, true], off());
  p.click('.buttons-select-all');
  same('Select All leaves the own folder out', [[2, 3, 4], [false, true]], [p.ticked(), off()]);
  p.click('.buttons-select-none');
  same('Deselect All turns both off', [[], [true, true]], [p.ticked(), off()]);
  p.tick(3);

  p.$(tabLink).tab('show');
  await settle();
  same('opening the tab asks for the state, with the node only', [1, 'poolstate', 'POST', '7', {}],
    [p.sent.length, p.last().sub, p.last().type, p.last().id, p.last().data]);
  check('Refresh is off meanwhile', p.isOff('#storagenode-pools-refresh'));
  p.$('#storagenode-pools-refresh').prop('disabled', false).trigger('click');
  same('and a second request does not start', 1, p.sent.length);
  p.last().reply(200, pages.now);
  await settle();
  same('the answer is drawn', ['Ready', 'Ready', 'Not exported'], p.states());
  check('the tick stays', !p.isOff('#storagenode-pools-remove') && p.$(p.rows()[2]).hasClass('selected'));
  same('an answer gives no toast', 0, p.toasts.length);
  p.click('#storagenode-pools-refresh');
  same('Refresh asks again', 2, p.sent.length);
  p.last().reply(200, pages.now);
  await settle();
  p.click('#storagenode-pools-refresh');
  p.last().reply(500, {error: 'broken'});
  await settle();
  same('after a failed request the rows stay and are Unknown', ['Unknown', 'Unknown', 'Unknown'], p.states());
  same('with a toast', [500, {error: 'broken'}], p.toasts[0]);
  check('and Refresh works again', !p.isOff('#storagenode-pools-refresh'));
  p = open(pages.all);
  p.$(tabLink).tab('show');
  await settle();
  p.last().reply(500, null);
  await settle();
  same('a disabled pool stays Disabled then', ['Unknown', 'Unknown', 'Disabled', 'Unknown'], p.states());

  p = open(pages.all, '#storagenode-pools');
  await settle();
  same('the hash of a reload opens the tab, which asks for the state', [true, 1, ''],
    [p.$('#storagenode-pools').hasClass('active'), p.sent.length, p.win.location.hash]);

  p.$.xhrPool.abortAll();
  await settle();
  same('a request that a click on a link ends gives no toast', 0, p.toasts.length);
  p.click('#storagenode-pools-refresh');
  same('and when the page stays, Refresh works', 2, p.sent.length);
  p.last().reply(200, pages.now);
  await settle();

  // ------------------------------------------------------- the sort and the search
  p = open(pages.sort);
  await settle();
  same('at first the order is that of the server', ['/p/50', '/p/1000', '/p/none', '/p/9'], p.paths());
  for (const title of ['Space', 'Images', 'Minimum free space']) {
    const head = p.$('#storagenode-pools-card .dt-scroll-head thead th').filter(function() { return p.$(this).text().trim() === title; });
    head[0].click();
    await settle();
    same(title + ' sorts by number', ['/p/none', '/p/9', '/p/50', '/p/1000'], p.paths());
    head[0].click();
    await settle();
    same(title + ' sorts by number, largest first', ['/p/1000', '/p/50', '/p/9', '/p/none'], p.paths());
  }
  p.$(tabLink).tab('show');
  await settle();
  p.last().reply(500, null);
  await settle();
  same('after a failed read no space is known to sort by', [null, null, null, null], p.table().rows().data().toArray().map(function(row) { return row.freeBytes; }));

  p = open(pages.sort);
  await settle();
  p.$('.dt-search input').val('/p/').trigger('input');
  const byImages = p.table().column(p.$('#storagenode-pools-card .dt-scroll-head thead th').filter(function() {
    return p.$(this).text().trim() === 'Images';
  })).index();
  p.table().order([byImages, 'desc']).draw();
  same('all rows, sorted', ['/p/1000', '/p/50', '/p/9', '/p/none'], p.paths());
  p.tick(2);
  p.$(tabLink).tab('show');
  await settle();
  const answer = JSON.parse(p.$('#storagenode-pools-view').text());
  answer.rows[3].state = '<span class="badge">Changed</span>';
  p.last().reply(200, answer);
  await settle();
  same('an answer keeps the sort, the search and the tick',
    [['/p/1000', '/p/50', '/p/9', '/p/none'], 'Changed', '/p/', '/p/', [5], [false, false]],
    [p.paths(), p.states()[2], p.table().search(), p.$('.dt-search input').val(), p.ticked(), [p.isOff('#storagenode-pools-remove'), p.isOff('#storagenode-pools-edit')]]);
  check('and the ticked row shows it', p.$(p.rows()[2]).hasClass('selected'));
  p.table().search('/p/1000').draw();
  same('a search leaves the rows that match', ['/p/1000'], p.paths());

  p = open(pages.all, '', true);
  p.$(tabLink).tab('show');
  await settle();
  same('the saved layout is still on its way', ['function', false], [typeof p.layout, p.table().settings()[0].bInitialised]);
  p.last().reply(200, pages.now);
  await settle();
  same('and an answer waits for it', [0, ''], [p.table().rows().count(), p.$('#storagenode-pools-at').text()]);
  p.layout();
  await settle();
  same('the table then shows the last answer', [['Ready', 'Ready', 'Not exported'], true],
    [p.states(), /^Read at /.test(p.$('#storagenode-pools-at').text())]);

  // ----------------------------------------------------------------- view only
  p = open(pages.view);
  p.$(tabLink).tab('show');
  await settle();
  same('view only: the rows, no request, no row of buttons and no Refresh', [['Ready', 'Ready', 'Disabled', 'Ready'], 0, 0, 0],
    [p.states(), p.sent.length, p.$('#storagenode-pools .btn-actionbox').length, p.$('#storagenode-pools-refresh').length]);
  check('view only: the toolbar stays, with nothing that ticks', p.toolbar().includes('Column Visibility') && !p.toolbar().some(function(text) { return /Select|Refresh/.test(text); }), p.toolbar());
  p.tick(1);
  same('view only: no row can be ticked', 0, p.$('#storagenode-pools-table tr.selected').length);
  p = open(pages.edit);
  p.$(tabLink).tab('show');
  await settle();
  same('storagenode.edit: the state, and Edit selected alone', [1, ['Edit selected']],
    [p.sent.length,
      p.$('#storagenode-pools .btn-actionbox button').toArray().map(function(b) { return p.$(b).text(); })]);
  p.tick(1);
  p.click('#storagenode-pools-edit');
  await settle();
  same('and it opens the dialog', '/data/<b>two</b>', p.$('#storagenode-pool-path').text());

  // ----------------------------------------------------------------------- Add
  const good = {passed: true, needsShared: false, problems: [], type: 'ext4 (abcd-1234)', mount: '/da<b>ta', size: '1.00 TiB'};
  p = open(pages.all);
  p.click('#storagenode-pools-add');
  await settle();
  check('Add is off at first', p.isOff('#storagenode-pool-add'));
  p.type('#poolpath', '/data/new');
  check('and with a text that nobody checked', p.isOff('#storagenode-pool-add'));
  p.click('#storagenode-pool-check');
  same('Check posts the text', ['poolcheck', {poolpath: '/data/new'}], [p.last().sub, p.last().data]);
  p.last().reply(200, good);
  await settle();
  check('Add is on after a check that passed', !p.isOff('#storagenode-pool-add'));
  same('the facts are text', ['ext4 (abcd-1234)', '/da<b>ta', '1.00 TiB'],
    p.$('#storagenode-pool-facts dd').toArray().map(function(dd) { return p.$(dd).text(); }));
  check('a folder that passed has no command', !p.shows('#storagenode-pool-command'));
  check('and show, with no checkbox', p.shows('#storagenode-pool-facts') && p.shows('#storagenode-pool-passed') && !p.shows('#poolshared'));
  p.type('#poolpath', '/data/new2');
  check('another text turns Add off, and the facts go', p.isOff('#storagenode-pool-add') && !p.shows('#storagenode-pool-facts'));
  p.click('#storagenode-pool-check');
  p.type('#poolpath', '/data/new3');
  p.last().reply(200, good);
  await settle();
  check('an answer for an old text is not used', p.isOff('#storagenode-pool-add') && !p.shows('#storagenode-pool-facts'));
  p.click('#storagenode-pool-check');
  p.last().reply(200, {passed: false, needsShared: false, problems: ['<b>one</b>', 'two'], command: "mkdir -p '/data/<b>'", type: '', mount: '', size: ''});
  await settle();
  same('each problem shows, as text', ['<b>one</b>', 'two'],
    p.$('#storagenode-pool-problems li').toArray().map(function(li) { return p.$(li).text(); }));
  check('and Add is off', p.isOff('#storagenode-pool-add') && !p.shows('#storagenode-pool-facts'));
  check('the command shows', p.shows('#storagenode-pool-command'));
  // The texts of all matches, so a <pre> that lost its <code> gives [].
  const command = function() {
    return p.$('#storagenode-pool-command pre > code').toArray().map(function(code) { return p.$(code).text(); });
  };
  same('as text, in the <code> of the block', ["mkdir -p '/data/<b>'"], command());
  p.type('#poolpath', '/data/new4');
  check('another text hides the command', !p.shows('#storagenode-pool-command'));
  same('and empties the <code>, which stays', [''], command());
  p.type('#poolpath', '/data/new3');
  p.click('#storagenode-pool-check');
  p.last().reply(500, {error: 'x'});
  await settle();
  check('a failed check leaves Add off, and Check on', p.isOff('#storagenode-pool-add') && !p.isOff('#storagenode-pool-check'));
  p.click('#storagenode-pool-check');
  p.last().reply(200, Object.assign({}, good, {needsShared: true, problems: ['shared']}));
  await settle();
  check('a shared disk shows the checkbox, and Add waits for it', p.shows('#poolshared') && p.isOff('#storagenode-pool-add'));
  p.$('#poolshared').prop('checked', true).trigger('change');
  check('then Add is on', !p.isOff('#storagenode-pool-add'));
  p.$('#pooladdminfree').val('1.5');
  p.$('#pooladdunit').val('TB');
  let before = p.sent.length;
  p.click('#storagenode-pool-add');
  p.click('#storagenode-pool-add');
  same('Add posts once', before + 1, p.sent.length);
  same('with all the values', ['pooladd', {poolpath: '/data/new3', minfree: '1.5', unit: 'TB', poolshared: '1'}], [p.last().sub, p.last().data]);
  p.last().reply(409, {error: 'no'});
  await settle();
  same('a refusal keeps the modal and the page', [0, false], [p.reloads.length, p.isOff('#storagenode-pool-add')]);
  p.click('#storagenode-pool-add');
  p.last().reply(200, {msg: 'ok'});
  same('a new pool loads the page again, on this tab', ['#storagenode-pools'], p.reloads);
  p.click('#storagenode-pools-add');
  same('the modal opens empty', ['', '', 'GB', true, false],
    [p.$('#poolpath').val(), p.$('#pooladdminfree').val(), p.$('#pooladdunit').val(), p.isOff('#storagenode-pool-add'), p.$('#poolshared').prop('checked')]);

  // ---------------------------------------------------------------------- Edit
  p = open(pages.all);
  const edit = function(at) {
    p.table().rows().deselect();
    p.tick(at);
    p.click('#storagenode-pools-edit');
  };
  edit(1);
  await settle();
  same('Edit selected shows the values of the ticked row, the path as text', ['/data/<b>two</b>', '50', 'GB', true, false],
    [p.$('#storagenode-pool-path').text(), p.$('#pooleditminfree').val(), p.$('#pooleditunit').val(),
      p.$('#poolenabled').prop('checked'), p.$('#pooldefault').prop('checked')]);
  const note = '#storagenode-pool-export-note p';
  check('the note of the export is hidden', !p.shows(note));
  p.$('#poolenabled').prop('checked', false).trigger('change');
  check('and shows when Enabled is off', p.shows(note));
  p.click('#storagenode-pool-save');
  same('only the change is posted', ['pooledit', {pool: '2', enabled: '0'}], [p.last().sub, p.last().data]);
  p.last().reply(200, {msg: 'ok'});
  same('and the page loads again', ['#storagenode-pools'], p.reloads);
  p.$('#poolenabled').prop('checked', true).trigger('change');
  p.$('#pooldefault').prop('checked', true);
  p.$('#pooleditminfree').val('0');
  p.click('#storagenode-pool-save');
  same('a minimum of 0 and the default', {pool: '2', minfree: '0', unit: 'GB', default: '1'}, p.last().data);
  p.last().reply(400, {error: 'no'});
  await settle();
  check('a refusal keeps the modal', p.$('#storagenode-pool-edit-modal').hasClass('show') && !p.isOff('#storagenode-pool-save'));
  p.click('#storagenode-pool-save');
  p.last().reply(404, {error: 'not found'});
  await settle();
  same('a pool that is gone: the table loads again', ['poolstate', false, 'not found'],
    [p.last().sub, p.$('#storagenode-pool-edit-modal').hasClass('show'), p.toasts[p.toasts.length - 1][1].error]);
  p.last().reply(200, pages.now);
  await settle();
  same('with the pools of now', 3, p.rows().length);
  edit(2);
  before = p.sent.length;
  p.click('#storagenode-pool-save');
  same('Update with no change posts nothing', before, p.sent.length);

  // -------------------------------------------------------------------- Remove
  p = open(pages.all);
  p.tick(1);
  p.tick(2);
  p.tick(3);
  p.click('#storagenode-pools-remove');
  await settle();
  const listed = function() {
    return p.$('#storagenode-pool-remove-list li').toArray().map(function(li) { return p.$(li).text(); });
  };
  same('the modal has the ticked paths, as text', ['/data/<b>two</b>', '/data/three', '/data/four'], listed());
  p.click('#storagenode-pool-remove');
  p.click('#storagenode-pool-remove');
  same('one request at a time', [1, 'poolremove', {pool: '2'}], [p.sent.length, p.last().sub, p.last().data]);
  p.last().reply(409, {error: '<i>3</i> images use this pool.'});
  same('a refusal does not stop the next one', [2, {pool: '3'}], [p.sent.length, p.last().data]);
  p.last().reply(200, {msg: 'ok'});
  p.last().reply(500, null);
  await settle();
  same('each refusal shows its path and its reason', ['/data/<b>two</b>: <i>3</i> images use this pool.', '/data/four: The server gave no answer.'], listed());
  same('the modal stays, and the table loads again', [true, 0, 'poolstate'],
    [p.$('#storagenode-pool-remove-modal').hasClass('show'), p.reloads.length, p.last().sub]);
  check('Remove is on again after a refusal', !p.isOff('#storagenode-pool-remove'));
  before = p.sent.length;
  p.click('#storagenode-pool-remove');
  same('it asks again for the refused pools only', [before + 1, 'poolremove', {pool: '2'}], [p.sent.length, p.last().sub, p.last().data]);
  check('and it is off while it asks', p.isOff('#storagenode-pool-remove'));
  p.last().reply(200, {msg: 'ok'});
  same('then for the next one', {pool: '4'}, p.last().data);
  p.last().reply(200, {msg: 'ok'});
  same('and with no refusal the page loads again', ['#storagenode-pools'], p.reloads);
  p = open(pages.all);
  p.tick(3);
  p.click('#storagenode-pools-remove');
  await settle();
  p.click('#storagenode-pool-remove');
  p.last().reply(500, {error: 'Internal <b>.', code: 'server.internal', instance: 'urn:fog:request:0123abcd0123abcd0123abcd0123abcd'});
  same('an internal error shows its reference (#4617)', ['/data/four: Internal <b>.\nReference: 0123abcd0123abcd0123abcd0123abcd'], listed());
  // Each command wraps in its box. The text has no line break, so a copy is one line.
  const commands = p.$('#storagenode-pools pre').toArray();
  check('each command wraps, and is one line', commands.length > 0 && commands.every(function(pre) {
    return p.$(pre).hasClass('fog-code-wrap') && !/\n/.test(p.$(pre).text());
  }), commands.map(function(pre) { return pre.outerHTML; }));
  p = open(pages.all);
  p.$(tabLink).tab('show');
  await settle();
  p.tick(1);
  p.tick(2);
  p.click('#storagenode-pools-remove');
  await settle();
  p.click('#storagenode-pool-remove');
  p.$('#storagenode-pool-remove-modal').modal('hide');
  await settle();
  p.click('#storagenode-pools-remove');
  await settle();
  check('no second removal starts while one is open', !p.$('#storagenode-pool-remove-modal').hasClass('show'));
  check('and Remove is off', p.isOff('#storagenode-pool-remove'));
  p.last().reply(200, {msg: 'ok'});
  await settle();
  same('a pool that goes after Cancel does not reload the page', 0, p.reloads.length);
  same('Cancel stops the pools that are left', ['poolstate', 'poolremove'], p.sent.map(function(s) { return s.sub; }));
  p.sent[0].reply(500, null);
  await settle();
  same('and the table loads after the request that was open', [3, 'poolstate'], [p.sent.length, p.last().sub]);
  p = open(pages.all);
  p.tick(1);
  p.tick(2);
  p.click('#storagenode-pools-remove');
  await settle();
  p.click('#storagenode-pool-remove');
  p.last().reply(409, {error: 'no'});
  p.last().reply(200, {msg: 'ok'});
  await settle();
  same('a refusal stays in the modal when the last pool goes', [0, ['/data/<b>two</b>: no']], [p.reloads.length, listed()]);
  p = open(pages.all);
  p.tick(1);
  p.tick(2);
  p.click('#storagenode-pools-remove');
  await settle();
  p.click('#storagenode-pool-remove');
  p.$.xhrPool.abortAll();
  await settle();
  same('a removal that a click on a link ends asks for no more', 1, p.sent.length);
  p = open(pages.all);
  p.tick(3);
  p.click('#storagenode-pools-remove');
  p.click('#storagenode-pool-remove');
  p.last().reply(200, {msg: 'ok'});
  same('with no refusal the page loads again, on this tab', ['#storagenode-pools'], p.reloads);

  console.log(failures ? failures + ' failed' : 'all passed');
  process.exit(failures ? 1 : 0);
}()).catch(function(e) {
  console.log('FAIL: ' + (e && e.stack || e));
  process.exit(1);
});
NODEEOF
