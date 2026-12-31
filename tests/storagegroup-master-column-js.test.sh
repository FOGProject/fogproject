#!/bin/bash
#
# The master node in the table of the Storage Nodes tab of a storage group, in
# the browser (#4223).
#
# This EXECUTES fog.storagegroup.edit.js with the real fog.common.js, jQuery,
# DataTables and Bootstrap on a DOM (jsdom), on the whole edit page that
# StorageGroupManagement draws. Only the server is a stand-in. It checks that:
#  - the badge is on each master of this group, and its column does not sort or
#    search;
#  - Make master is on for one node of this group that is not the only master,
#    and says why not for each other choice;
#  - its dialog names the node as text, and Cancel, Esc and a close post nothing;
#  - the confirm posts once, and a refusal changes nothing in the table;
#  - after a success the badge and the note of the info card follow;
#  - with two masters both have the badge, the note stays, and one of them can
#    become the only one;
#  - the select and its card are gone, and nothing asks for them;
#  - a viewer sees the badge, and no button and no dialog.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node, php or jsdom missing the test FAILS if CI is
# set, and prints SKIP otherwise.
#
# Usage: bash tests/storagegroup-master-column-js.test.sh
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
FogTestHarness::boot('storagegroup-master-column-js');
FogTestHarness::fakeDb();
$user = (new \FOG\Items\User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_registry', null);
$GLOBALS['node'] = 'storagegroup';
$GLOBALS['sub'] = 'edit';
$out = [];
foreach (['edit' => ['storagegroup.view', 'storagegroup.edit'], 'view' => ['storagegroup.view']] as $who => $perms) {
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    $class = new \ReflectionClass(\FOG\Pages\StorageGroupManagement::class);
    $page = $class->newInstanceWithoutConstructor();
    $obj = $class->getProperty('obj');
    if (PHP_VERSION_ID < 80100) {
        $obj->setAccessible(true);
    }
    $obj->setValue($page, (new \FOG\Items\StorageGroup())->set('id', 7)->set('name', 'Group A'));
    ob_start();
    $page->edit();
    $out[$who] = (string)ob_get_clean();
}
while (ob_get_level()) {
    ob_end_clean();
}
echo json_encode($out);
PHPEOF

grep -q 'storagegroup-storagenode-table' "$WORK/pages.json" || {
    echo "FAIL: StorageGroupManagement drew no tab"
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
  const ok = JSON.stringify(want) === JSON.stringify(got);
  console.log((ok ? 'ok  ' : 'FAIL: ') + name + (ok ? '' : ' (want ' + JSON.stringify(want) + ', got ' + JSON.stringify(got) + ')'));
  failures += ok ? 0 : 1;
}
const REFUSED = 'This storage node is not in this storage group. Nothing was changed.';
const HINT = 'Select one node of this group that is not the master.';
const FIRST = 'Select one or more rows first';
const TABLE = '#storagegroup-storagenode-table', BUTTON = '#storagegroup-storagenode-master-send',
  DIALOG = '#storagegroup-master-modal', NOTE = '#storagegroup-note-master';

/** The edit page of group 7. nodes is what the server has: id => [name, is it
 *  in this group, is it a master]. */
async function open(who, nodes) {
  const dom = new jsdom.JSDOM('<!doctype html><body>'
    + '<input type="hidden" id="pageLength" value="10"><input type="hidden" id="scrollMode" value="paged">'
    + pages[who] + '</body>', {
    runScripts: 'outside-only',
    pretendToBeVisual: true,
    virtualConsole: new jsdom.VirtualConsole(),
    url: 'https://fog.example/fog/management/index.php?node=storagegroup&sub=edit&id=7'
  });
  const win = dom.window;
  win.Pace = {track: function(fn) { fn(); }, ignore: function(fn) { fn(); }};
  const run = function(rel) {
    win.eval(fs.readFileSync(path.join(JSDIR, rel), 'utf8'));
  };
  ['jquery.min.js', 'bootstrap5.bundle.min.js', 'moment.min.js', 'datatables.min.js', 'dataTables.dateTime.min.js',
    'fog/fog.conditional.fields.js', 'fog/fog.common.js'].forEach(run);
  const $ = win.$;
  const page = {$: $, posts: [], lists: [], other: [], waiting: 0, toasts: [], errors: []};
  win.addEventListener('error', function(e) { page.errors.push(e.message); });
  $.fx.off = true;
  $.registerGeneralTab = function() {};
  $.notifyFromAPI = function(answer) { page.toasts.push(answer && (answer.msg || answer.error)); };

  // The rows as getStorageNodesList() sends them: the nodes of this group first.
  const list = function(data) {
    const all = Object.keys(nodes).map(Number).map(function(id) {
      const [name, on, master] = nodes[id];
      return {
        id: id, name: name, mainLink: '<a href="#">' + $.escapeHtml(name) + '</a>', isMaster: master ? '1' : '0',
        association: on ? 'associated' : 'dissociated', master: on && master
      };
    }).sort(function(a, b) { return a.association.localeCompare(b.association) || a.id - b.id; });
    return {draw: Number(data.get('draw')), recordsTotal: all.length, recordsFiltered: all.length, data: all, _searchtypes: {}};
  };
  $.ajaxTransport('+*', function(request) {
    return {
      send: function(headers, complete) {
        const sub = (/[?&]sub=(\w+)/.exec(request.url) || [])[1] || '';
        const data = new URLSearchParams(request.data || '');
        const reply = function(status, answer) {
          complete(status, 'x', {text: JSON.stringify(answer)}, 'Content-Type: application/json');
        };
        // Never in the same step, as with a real server.
        const later = function(answer) {
          page.waiting++;
          setTimeout(function() {
            page.waiting--;
            reply(200, answer());
          }, 1);
        };
        if (sub.toLowerCase() === 'getstoragenodeslist') {
          page.lists.push(data);
          later(function() { return list(data); });
        } else if (/^get\w+List$/.test(sub)) {
          later(function() { return {draw: Number(data.get('draw')), recordsTotal: 0, recordsFiltered: 0, data: [], _searchtypes: {}}; });
        } else if (sub === 'edit') {
          page.posts.push({
            url: request.url, type: request.type, data: Array.from(data.entries()),
            refuse: function() { reply(400, {error: REFUSED}); },
            // The server makes the change, and the answer comes after that.
            accept: function(change) {
              Object.assign(nodes, change);
              reply(202, {msg: 'saved'});
            }
          });
        } else {
          page.other.push(sub);
          later(function() { return {}; });
        }
      },
      abort: function() {}
    };
  });
  run('fog/storagegroup/fog.storagegroup.edit.js');
  page.win = win;
  // The page has five tables, and each asks for its layout and then its rows.
  page.settle = async function() {
    do {
      await fogPage.settle(win);
    } while (page.waiting);
  };
  page.rows = function() { return $(TABLE + ' tbody tr').toArray(); };
  // Each row: its ID, and the text of its second cell.
  page.badges = function() {
    return page.rows().map(function(tr) { return [Number(tr.id), $(tr).children().eq(1).text()]; });
  };
  page.api = function() { return $(TABLE).DataTable(); };
  page.ticked = function() { return page.api().rows({selected: true}).ids().toArray().map(Number); };
  // A real click: jQuery's trigger() also runs the handlers of a button that is off.
  page.click = async function(sel) {
    $(sel)[0].click();
    await page.settle();
  };
  // Ticks these rows, and no other one. Not by the first cell, which can hold the
  // arrow of the details.
  page.tick = async function() {
    page.api().rows().deselect();
    Array.from(arguments).forEach(function(id) { $(TABLE + ' tbody tr#' + id).children().eq(1).trigger('click'); });
    await page.settle();
  };
  // Is the button on, and what does it say when it is off?
  page.make = function() { return [!$(BUTTON).prop('disabled'), $(BUTTON).attr('title') || '']; };
  page.isOpen = function() { return $(DIALOG).hasClass('show'); };
  page.last = function() { return page.posts[page.posts.length - 1]; };
  page.note = function() { return $(NOTE).text(); };
  page.text = function() { return $(DIALOG + ' .modal-body').text(); };
  await page.settle();
  return page;
}

// Node 9 is the master of another group.
const nodes = function(more) {
  return Object.assign({
    1: ['n1', true, true], 2: ['<b>n2</b> %1$s', true, false], 3: ['n3', true, false], 8: ['n8', false, false], 9: ['n9', false, true]
  }, more);
};
const M = 'Master';

(async function() {
  // -------------------------------------------------------------- the column
  let p = await open('edit', nodes());
  const heads = p.$(TABLE + ' thead tr').first().children().toArray();
  same('the columns', ['Storage Node Name', 'Master', 'Associated'], heads.map(function(th) { return p.$(th).text().trim(); }));
  same('the badge is on the master of this group, and not on the master of another group',
    [[1, M], [2, ''], [3, ''], [8, ''], [9, '']], p.badges());
  same('the badge has its color', 1, p.$(p.rows()[0]).children().eq(1).find('span.badge.text-bg-primary').length);
  const sent = p.lists[0];
  same('the column does not sort and does not search', ['master', 'false', 'false'],
    ['columns[1][data]', 'columns[1][orderable]', 'columns[1][searchable]'].map(function(key) { return sent.get(key); }));
  same('there is no select, no old card and no Remove selected', [0, 0, 0],
    [p.$('#storagegroup-storagenode select#storagenode').length, p.$('#storagenodeselector').length, p.$('#storagegroup-storagenode-remove').length]);
  same('nothing asks for the old select', [], p.other.filter(function(sub) { return /Master/.test(sub); }));
  same('the note of the info card', 'n1', p.note());

  // -------------------------------------------------------------- the button
  same('no ticked row: off, with the hint of the whole row', [false, FIRST], p.make());
  await p.tick(2);
  same('one member: on', [true, ''], p.make());
  await p.tick(1);
  same('the only master: off', [false, HINT], p.make());
  await p.tick(8);
  same('a member of another group: off', [false, HINT], p.make());
  await p.tick(9);
  same('the master of another group: off', [false, HINT], p.make());
  await p.tick(2, 3);
  same('two rows: off', [false, HINT], p.make());

  // -------------------------------------------------------------- the dialog
  await p.tick(2);
  const leave = {
    Cancel: function() { p.$(DIALOG + '-cancel')[0].click(); },
    Esc: function() { p.$(DIALOG)[0].dispatchEvent(new p.win.KeyboardEvent('keydown', {key: 'Escape', bubbles: true})); },
    'a close': function() { p.$(DIALOG).modal('hide'); }
  };
  for (const way of Object.keys(leave)) {
    await p.click(BUTTON);
    same(way + ': the dialog was open', true, p.isOpen());
    leave[way]();
    await p.settle();
    same(way + ' posts nothing, and the tick stays', [false, 0, [2], [true, '']], [p.isOpen(), p.posts.length, p.ticked(), p.make()]);
  }
  await p.click(BUTTON);
  const N = '<b>n2</b> %1$s';
  same('the dialog names the node as text', [N + ' becomes the master of this group. FOG then copies the images and snapins of ' + N
    + ' to the other nodes of the group. Files that differ there are replaced, and files that ' + N
    + ' does not have can be deleted there. Captures also go to ' + N + '. Make sure that ' + N
    + ' has all images and snapins of this group.', 0], [p.text(), p.$(DIALOG + ' .modal-body b').length]);
  same('its title, and the delete dialog is not used', ['Make master', false],
    [p.$(DIALOG + ' .modal-header .card-title').text(), p.$('#deleteModal').hasClass('show')]);
  same('Cancel is on the left, Make master is red on the right', [true, true, 'Make master'],
    [p.$(DIALOG + '-cancel').hasClass('float-start'), p.$(DIALOG + '-confirm').is('.btn-danger.float-end'), p.$(DIALOG + '-confirm').text()]);

  // ---------------------------------------------------------------- the post
  await p.click(DIALOG + '-confirm');
  await p.click(DIALOG + '-confirm');
  same('a double click posts once, the fields of the old select', [1, 'POST', [['confirmmaster', '1'], ['master', '2']]],
    [p.posts.length, p.last().type, p.last().data]);
  same('to the address of the tab', true, /node=storagegroup&sub=edit&id=7/.test(p.last().url) && p.last().url.includes('tab=storagegroup-storagenode'));
  const before = p.badges(), loads = p.lists.length;
  p.last().refuse();
  await p.settle();
  same('a refusal shows its reason, and nothing moves', [[REFUSED], before, loads, 'n1', [2]],
    [p.toasts, p.badges(), p.lists.length, p.note(), p.ticked()]);
  await p.click(DIALOG + '-confirm');
  p.last().accept({1: ['n1', true, false], 2: [N, true, true]});
  await p.settle();
  same('after a success the dialog is closed, the badge moved and no row is ticked', [2, false, [[1, ''], [2, M], [3, ''], [8, ''], [9, '']], []],
    [p.posts.length, p.isOpen(), p.badges(), p.ticked()]);
  same('...and the note follows, as text', [N, 0], [p.note(), p.$(NOTE + ' b').length]);

  // ------------------------------------------------------------------ an add
  p.$('#storagegroup-storagenode-associate-9')[0].click();
  await p.settle();
  same('an add posts the node', [['confirmadd', '1'], ['additems[]', '9']], p.last().data);
  p.last().accept({9: ['n9', true, false]});
  await p.settle();
  same('a master that is added arrives with no badge, and the note stays', [[[1, ''], [2, M], [3, ''], [9, ''], [8, '']], N], [p.badges(), p.note()]);
  same('the box of a node of this group is off: it is not removed', [true, false],
    [3, 8].map(function(id) { return p.$('#storagegroup-storagenode-associate-' + id).prop('disabled'); }));

  // ------------------------------------------------------------- two masters
  p = await open('edit', nodes({3: ['n3', true, true]}));
  same('two masters: both have the badge, and the note stays as the server drew it', [[[1, M], [2, ''], [3, M], [8, ''], [9, '']], 'None'], [p.badges(), p.note()]);
  await p.tick(3);
  same('one of them can be ticked', [true, ''], p.make());
  await p.click(BUTTON);
  await p.click(DIALOG + '-confirm');
  same('...and posted', [['confirmmaster', '1'], ['master', '3']], p.last().data);
  p.last().accept({1: ['n1', true, false]});
  await p.settle();
  same('...and it is the only one', [[[1, ''], [2, ''], [3, M], [8, ''], [9, '']], 'n3'], [p.badges(), p.note()]);

  // ------------------------------------------------- no master, and no node
  p = await open('edit', nodes({1: ['n1', true, false]}));
  await p.tick(1);
  same('no master: no badge, the note stays, and a member can be chosen', [0, 'None', [true, '']],
    [p.$(TABLE + ' tbody .badge').length, p.note(), p.make()]);
  p = await open('edit', {9: ['n9', false, true]});
  same('no node in the group: no badge, and the note stays', [[[9, '']], 'None'], [p.badges(), p.note()]);
  same('no script error', [], p.errors);

  // -------------------------------------------------------------- the viewer
  p = await open('view', nodes());
  same('a viewer sees the badge and the note, and no button and no dialog', [[1, M], 'n1', true, 0],
    [p.badges()[0], p.note(), p.$(BUTTON).closest('.d-none').length > 0, p.$(DIALOG).length]);
  same('no script error for a viewer', [], p.errors);

  console.log(failures ? failures + ' failed' : 'all passed');
  process.exit(failures ? 1 : 0);
}()).catch(function(e) {
  console.log('FAIL: ' + (e && e.stack || e));
  process.exit(1);
});
NODEEOF
