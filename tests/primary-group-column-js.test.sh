#!/bin/bash
#
# The primary storage group in the table of the Storage Groups tab, for an image
# and for a snapin, in the browser (#4222).
#
# This EXECUTES fog.image.edit.js and fog.snapin.edit.js with the real
# fog.common.js, jQuery, DataTables and Bootstrap on a DOM (jsdom), on the HTML
# that the two pages draw. Only the server is a stand-in. It checks that:
#  - the badge is on the primary group only, and its column does not sort or
#    search;
#  - Make primary is on for one associated group that is not the primary one,
#    and says why not for each other choice;
#  - its dialog names the group as text, and Cancel, Esc and a close post
#    nothing;
#  - the confirm posts once, and a refusal changes nothing in the table;
#  - after a success the badge and the note of the info card follow, on the same
#    page of the table;
#  - the checkbox of the primary group is off while another group is associated,
#    also one that is not loaded;
#  - the Newest Copy card shows only with a newer copy, and its two actions only
#    for a user who may use them;
#  - a viewer sees the badge, and no button and no dialog.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node, php or jsdom missing the test FAILS if CI is
# set, and prints SKIP otherwise.
#
# Usage: bash tests/primary-group-column-js.test.sh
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
FogTestHarness::boot('primary-group-column-js');
FogTestHarness::fakeDb();
$user = (new \FOG\Items\User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_registry', null);
$out = [];
foreach (['image' => 'Image', 'snapin' => 'Snapin'] as $node => $name) {
    foreach (['edit' => ["$node.view", "$node.edit"], 'view' => ["$node.view"]] as $who => $perms) {
        FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
        // tabFields() sets this lock for a user who may not edit.
        FogTestHarness::setStatic('FOGPage', '_editLocked', 'view' === $who);
        $GLOBALS['node'] = $node;
        $GLOBALS['sub'] = 'edit';
        $class = new \ReflectionClass('FOG\\Pages\\' . $name . 'Management');
        $page = $class->newInstanceWithoutConstructor();
        $obj = $class->getProperty('obj');
        if (PHP_VERSION_ID < 80100) {
            $obj->setAccessible(true);
        }
        $item = 'FOG\\Items\\' . $name;
        $obj->setValue($page, (new $item())->set('id', 7));
        ob_start();
        $page->{$node . 'Storagegroups'}();
        $out[$node][$who] = (string)ob_get_clean();
    }
}
while (ob_get_level()) {
    ob_end_clean();
}
echo json_encode($out);
PHPEOF

grep -q 'snapin-storagegroup-table' "$WORK/pages.json" || {
    echo "FAIL: the pages drew no tab"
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
  console.log((cond ? 'ok  ' : 'FAIL: ') + name + (cond || got === undefined ? '' : ' (got ' + JSON.stringify(got) + ')'));
  failures += cond ? 0 : 1;
}
function same(name, want, got) {
  check(name, JSON.stringify(want) === JSON.stringify(got), got);
}
const REFUSED = 'This storage group is not associated. Nothing was changed.';
const HINT = 'Select one associated group that is not the primary group.';
const LOCKED = 'Make another group primary first, or use Remove selected.';

/** The edit page of item 7. state is what the server has: names of the groups,
 *  linked, primary and newest; length is the number of rows on one page. */
async function open(node, who, state, length) {
  const dom = new jsdom.JSDOM('<!doctype html><body>'
    + '<input type="hidden" id="pageLength" value="' + (length || 10) + '"><input type="hidden" id="scrollMode" value="paged">'
    + '<div id="edit-info-card"><div id="image-note-primary">from the server</div></div>'
    + pages[node][who] + '</body>', {
    runScripts: 'outside-only',
    pretendToBeVisual: true,
    virtualConsole: new jsdom.VirtualConsole(),
    url: 'https://fog.example/fog/management/index.php?node=' + node + '&sub=edit&id=7'
  });
  const win = dom.window;
  win.Pace = {track: function(fn) { fn(); }, ignore: function(fn) { fn(); }};
  const run = function(rel) {
    win.eval(fs.readFileSync(path.join(JSDIR, rel), 'utf8'));
  };
  ['jquery.min.js', 'bootstrap5.bundle.min.js', 'moment.min.js', 'datatables.min.js', 'dataTables.dateTime.min.js',
    'fog/fog.conditional.fields.js', 'fog/fog.common.js'].forEach(run);
  const $ = win.$;
  const page = {win: win, $: $, state: state, posts: [], lists: [], asked: 0, waiting: 0, other: [], toasts: [], errors: []};
  win.addEventListener('error', function(e) { page.errors.push(e.message); });
  $.fx.off = true;
  $.fn.slider = function() { return this; };
  $.fn.initSnapinCommandUI = function() { return this; };
  $.registerGeneralTab = function() {};
  $.notifyFromAPI = function(answer) { page.toasts.push(answer && (answer.msg || answer.error)); };

  // The rows as getStoragegroupsList() sends them: the associated ones first.
  const list = function(data) {
    const all = Object.keys(state.names).map(Number).map(function(id) {
      const on = state.linked.includes(id);
      return {
        id: id, name: state.names[id], mainLink: '<a href="#">' + $.escapeHtml(state.names[id]) + '</a>',
        association: on ? 'associated' : 'dissociated', primary: on && id === state.primary
      };
    }).sort(function(a, b) { return a.association.localeCompare(b.association) || a.id - b.id; });
    const from = Number(data.get('start'));
    return {
      draw: Number(data.get('draw')), recordsTotal: all.length, recordsFiltered: all.length,
      recordsAssociated: state.linked.length, data: all.slice(from, from + Number(data.get('length'))),
      _searchtypes: {mainLink: 'string', primary: false, association: false}
    };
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
        if (sub === 'getStoragegroupsList') {
          page.lists.push(data);
          later(function() { return list(data); });
        } else if (/PrimaryStoragegroups$/.test(sub)) {
          page.asked++;
          reply(200, state.newest || {newest: ''});
        } else if (sub === 'edit' || /copy$/.test(sub)) {
          page.posts.push({
            url: request.url, type: request.type, data: Array.from(data.entries()),
            refuse: function() { reply(400, {error: REFUSED}); },
            // The server makes the change, and the answer comes after that.
            accept: function(change) {
              Object.assign(state, change);
              reply(202, {msg: 'saved'});
            }
          });
        } else {
          // The saved layout.
          later(function() { return {}; });
        }
      },
      abort: function() {}
    };
  });
  run('fog/' + node + '/fog.' + node + '.edit.js');
  const table = '#' + node + '-storagegroup-table', button = '#' + node + '-storagegroup-primary-send',
    dialog = '#' + node + '-primary-modal';
  page.button = button;
  page.dialog = dialog;
  // On a busy machine the wait of fogPage.settle() can end before an answer that
  // another answer started has come.
  page.settle = async function() {
    do {
      await fogPage.settle(win);
    } while (page.waiting);
  };
  page.rows = function() { return $(table + ' tbody tr').toArray(); };
  page.ids = function() { return page.rows().map(function(tr) { return Number(tr.id); }); };
  // Which rows have the badge, by the text of their second cell.
  page.badges = function() {
    return page.rows().map(function(tr) { return $(tr).children().eq(1).text(); });
  };
  page.api = function() { return $(table).DataTable(); };
  page.ticked = function() { return page.api().rows({selected: true}).ids().toArray().map(Number); };
  page.box = function(id) { return $('#' + node + '-storagegroup-associate-' + id); };
  // A real click: jQuery's trigger() also runs the handlers of a button that is off.
  page.click = async function(sel) {
    $(sel)[0].click();
    await page.settle();
  };
  // Ticks these rows, and no other one.
  page.tick = async function() {
    page.api().rows().deselect();
    Array.from(arguments).forEach(function(id) { $(table + ' tbody tr#' + id).children().first().trigger('click'); });
    await page.settle();
  };
  // Is the button on, and what does it say when it is off?
  page.make = function() { return [!$(button).prop('disabled'), $(button).attr('title') || '']; };
  page.isOpen = function() { return $(dialog).hasClass('show'); };
  page.last = function() { return page.posts[page.posts.length - 1]; };
  page.shows = function(sel) { return $(sel).length > 0 && $(sel).closest('.d-none').length === 0; };
  page.note = function() { return $('#image-note-primary').text(); };
  await page.settle();
  return page;
}

const groups = function(more) {
  return Object.assign({
    names: {1: 'Alpha', 2: '<b>Beta</b> %1$s', 3: 'Gamma', 4: 'Delta'}, linked: [1, 2, 3], primary: 1
  }, more);
};

(async function() {
  for (const node of ['image', 'snapin']) {
    const say = function(text) { return node + ': ' + text; };
    // The master of a group has its own note on the image page only.
    const noteOf = function(name) { return node === 'image' ? name : 'from the server'; };

    // ------------------------------------------------------------ the column
    let p = await open(node, 'edit', groups());
    const heads = p.$('#' + node + '-storagegroup-table thead tr').first().children().toArray();
    same(say('the columns'), ['Storage Group Name', 'Primary', 'Associated'], heads.map(function(th) { return p.$(th).text().trim(); }));
    same(say('the associated groups come first, and one has the badge'), [[1, 2, 3, 4], ['Primary', '', '', '']], [p.ids(), p.badges()]);
    same(say('the badge has its color'), 1, p.$(p.rows()[0]).children().eq(1).find('span.badge.text-bg-primary').length);
    same(say('there is no select and no old card'), [0, 0], [p.$('#' + node + '-storagegroup-table').closest('body').find('select#storagegroup').length, p.$('#storagegroupselector').length]);
    const sent = p.lists[0];
    same(say('the column does not sort and does not search'), ['primary', 'false', 'false', 'association', 'true'],
      ['columns[1][data]', 'columns[1][orderable]', 'columns[1][searchable]', 'columns[2][data]', 'columns[2][orderable]'].map(function(key) { return sent.get(key); }));
    same(say('the association is the first sort key'), ['2', 'asc'], [sent.get('order[0][column]'), sent.get('order[0][dir]')]);
    const loads = p.lists.length;
    heads[1].click();
    await p.settle();
    same(say('a click on the heading sorts nothing'), loads, p.lists.length);
    same(say('the note of the info card'), noteOf('Alpha'), p.note());

    // ------------------------------------------------------------ the button
    same(say('no ticked row: off, with the hint of the whole row'), [false, 'Select one or more rows first'], p.make());
    await p.tick(2);
    same(say('one associated group that is not the primary one: on'), [true, ''], p.make());
    await p.tick(1);
    same(say('the primary group: off'), [false, HINT], p.make());
    await p.tick(4);
    same(say('a group that is not associated: off'), [false, HINT], p.make());
    await p.tick(2, 3);
    same(say('two groups: off'), [false, HINT], p.make());
    p.$('#' + node + '-storagegroup-table').closest('.dt-container').find('.buttons-select-all')[0].click();
    await p.settle();
    same(say('Select All: off'), [[1, 2, 3, 4], [false, HINT]], [p.ticked(), p.make()]);
    await p.tick();
    same(say('nothing ticked again: the first hint'), [false, 'Select one or more rows first'], p.make());

    // ------------------------------------------------------------ the dialog
    await p.tick(2);
    const leave = {
      Cancel: function() { p.$(p.dialog + '-cancel')[0].click(); },
      Esc: function() { p.$(p.dialog)[0].dispatchEvent(new p.win.KeyboardEvent('keydown', {key: 'Escape', bubbles: true})); },
      'a close': function() { p.$(p.dialog).modal('hide'); }
    };
    for (const way of Object.keys(leave)) {
      await p.click(p.button);
      check(say(way + ': the dialog was open'), p.isOpen());
      leave[way]();
      await p.settle();
      same(say(way + ' posts nothing, and the tick stays'), [false, 0, [2], [true, '']], [p.isOpen(), p.posts.length, p.ticked(), p.make()]);
    }
    await p.click(p.button);
    const text = p.$(p.dialog + ' .modal-body').text();
    check(say('the group is named as text'), text.startsWith('<b>Beta</b> %1$s becomes the primary group. ')
      && 0 === p.$(p.dialog + ' .modal-body b').length, text);
    same(say('in each place'), 4, text.split('<b>Beta</b>').length);
    check(say('the other delete dialog is not used'), !p.$('#deleteModal').hasClass('show'));
    check(say('Cancel is on the left, Make primary is red on the right'), p.$(p.dialog + '-cancel').hasClass('float-start')
      && p.$(p.dialog + '-confirm').is('.btn-danger.float-end') && p.$(p.dialog + '-confirm').text() === 'Make primary');

    // -------------------------------------------------------------- the post
    await p.click(p.dialog + '-confirm');
    await p.click(p.dialog + '-confirm');
    same(say('a double click posts once, the fields of the old select'), [1, 'POST', [['confirmprimary', '1'], ['primary', '2']]],
      [p.posts.length, p.last().type, p.last().data]);
    check(say('to the address of the tab'), p.last().url.includes('node=' + node + '&sub=edit&id=7')
      && p.last().url.includes('tab=' + node + '-storagegroup'), p.last().url);
    same(say('both buttons are off meanwhile'), [false, true], [p.make()[0], p.$(p.dialog + '-confirm').prop('disabled')]);
    const before = p.lists.length;
    p.last().refuse();
    await p.settle();
    same(say('a refusal shows its message, and nothing moves'), [[REFUSED], [2], ['Primary', '', '', ''], before, true],
      [p.toasts, p.ticked(), p.badges(), p.lists.length, p.make()[0]]);
    same(say('...and the note stays'), noteOf('Alpha'), p.note());
    const asked = p.asked;
    await p.click(p.dialog + '-confirm');
    p.last().accept({primary: 2});
    await p.settle();
    same(say('after a success the dialog is closed, the badge moved and no row is ticked'), [2, false, ['', 'Primary', '', ''], []],
      [p.posts.length, p.isOpen(), p.badges(), p.ticked()]);
    same(say('...and the note follows'), noteOf('<b>Beta</b> %1$s'), p.note());
    same(say('...as text'), 0, p.$('#image-note-primary b').length);
    same(say('the newest copy is asked for again at once, on the image page only'), node === 'image' ? asked + 1 : 0, p.asked);
    await p.tick(1);
    await p.click(p.button);
    check(say('the next dialog names the next group'), p.$(p.dialog + ' .modal-body').text().startsWith('Alpha becomes'));
    same(say('and its button is on'), false, p.$(p.dialog + '-confirm').prop('disabled'));

    // ------------------------------------------- a table with more than one page
    p = await open(node, 'edit', groups(), 2);
    p.api().page(1).draw(false);
    await p.settle();
    same(say('the second page has no badge, and the note stays'), [[3, 4], ['', ''], noteOf('Alpha')], [p.ids(), p.badges(), p.note()]);
    await p.tick(3);
    await p.click(p.button);
    await p.click(p.dialog + '-confirm');
    p.last().accept({primary: 3});
    await p.settle();
    same(say('the table stays on its page'), [[3, 4], ['Primary', '']], [p.ids(), p.badges()]);
    same(say('and the note is right'), noteOf('Gamma'), p.note());

    // ----------------------------------------------------------- the checkbox
    p = await open(node, 'edit', groups({linked: [1, 3]}), 1);
    same(say('the primary group is locked while another one, that is not loaded, is associated'), [[1], true, LOCKED],
      [p.ids(), p.box(1).prop('disabled'), p.box(1).attr('title')]);
    p = await open(node, 'edit', groups());
    same(say('the other groups are not locked'), [true, false, false, false], [1, 2, 3, 4].map(function(id) { return p.box(id).prop('disabled'); }));
    p.box(1)[0].click();
    same(say('a click on the locked one posts nothing'), 0, p.posts.length);
    await p.tick(1);
    await p.click('#' + node + '-storagegroup-remove');
    await p.click('#confirmstoragegroupDeleteModal');
    same(say('Remove selected removes the primary group'), [['confirmdel', '1'], ['remitems[]', '1']], p.last().data);
    p.last().accept({linked: [2, 3], primary: 2});
    await p.settle();
    same(say('and the badge is on the group that takes over'), [[2, 3, 1, 4], ['Primary', '', '', '']], [p.ids(), p.badges()]);
    p.box(3)[0].click();
    p.last().accept({linked: [2]});
    await p.settle();
    same(say('the only group is not locked'), [false, undefined], [p.box(2).prop('disabled'), p.box(2).attr('title')]);
    p.box(2)[0].click();
    same(say('and a click removes it'), [['confirmdel', '1'], ['remitems[]', '2']], p.last().data);
    p.last().accept({linked: [], primary: 0});
    await p.settle();
    same(say('no group is left: no badge, and the note stays'), [['', '', '', ''], noteOf('<b>Beta</b> %1$s')], [p.badges(), p.note()]);

    // -------------------------------------------------------------- the viewer
    p = await open(node, 'view', groups());
    same(say('a viewer sees the badge, and no button and no dialog'), [['Primary', '', '', ''], false, 0],
      [p.badges(), p.shows(p.button), p.$(p.dialog).length]);
    same(say('no script error'), [], p.errors);
  }

  // ------------------------------------------------------- the Newest Copy card
  const card = '#image-newest-card';
  const stuck = {
    newest: 'Newest copy: <b>Gamma</b> (landing not confirmed)',
    stuck: {group: 3, confirmText: 'confirm <b>it</b>', primaryText: 'use the primary'}
  };
  let p = await open('image', 'edit', groups());
  same('with no newer copy the card is hidden', [1, false], [p.asked, p.shows(card)]);
  p.state.newest = {newest: 'Newest copy: Gamma'};
  p.box(4)[0].click();
  p.last().accept({linked: [1, 2, 3, 4]});
  await p.settle();
  same('an add asks again, and the card shows with no action', [2, true, 'Newest copy: Gamma', false],
    [p.asked, p.shows(card), p.$('#image-storagegroup-newest').text(), p.shows('#image-newest-confirm-open')]);
  p.state.newest = stuck;
  await p.tick(4);
  await p.click('#image-storagegroup-remove');
  await p.click('#confirmstoragegroupDeleteModal');
  p.last().accept({linked: [1, 2, 3]});
  await p.settle();
  same('a remove asks again, and a stuck landing has its two actions', [3, stuck.newest, 0, true, true],
    [p.asked, p.$('#image-storagegroup-newest').text(), p.$(card + ' b').length, p.shows('#image-newest-confirm-open'), p.shows('#image-newest-primary-open')]);
  check('Confirm branch copy is on the right, Use primary copy is red on the left',
    p.$('#image-newest-confirm-open').is('.btn-primary.float-end') && p.$('#image-newest-primary-open').is('.btn-danger.float-start'));
  for (const [name, sub, text] of [['confirm', 'confirmnewestcopy', stuck.stuck.confirmText], ['primary', 'useprimarycopy', stuck.stuck.primaryText]]) {
    await p.click('#image-newest-' + name + '-open');
    same(sub + ': its dialog has the text of the server', [true, text], [p.$('#image-newest-' + name + '-modal').hasClass('show'), p.$('#image-newest-' + name + '-modal-text').text()]);
    const asked = p.asked;
    await p.click('#image-newest-' + name + '-send');
    check(sub + ': the address', p.last().url.includes('sub=' + sub), p.last().url);
    same(sub + ': the post', [['imageid', '7'], ['groupid', '3']], p.last().data);
    p.last().accept(name === 'primary' ? {newest: {newest: ''}} : {});
    await p.settle();
    same(sub + ': the card is asked for again', [asked + 1, name === 'confirm'], [p.asked, p.shows(card)]);
  }
  p = await open('image', 'view', groups({newest: {newest: stuck.newest}}));
  same('a viewer sees the newest copy, and no action', [true, 0], [p.shows(card), p.$(card + ' button').length]);

  // An image that uses the WIM file of another image has no such tab.
  pages.image.none = '';
  p = await open('image', 'none', groups());
  same('with no tab nothing is asked, and the page works', [0, 0, []], [p.asked, p.lists.length, p.errors]);

  console.log(failures ? failures + ' failed' : 'all passed');
  process.exit(failures ? 1 : 0);
}()).catch(function(e) {
  console.log('FAIL: ' + (e && e.stack || e));
  process.exit(1);
});
NODEEOF
