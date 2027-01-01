#!/bin/bash
#
# Recently Deleted restores or deletes several rows with one click.
#
# This EXECUTES fog.recyclebin.list.js with the real fog.common.js, jQuery,
# DataTables and Bootstrap on a DOM (jsdom), on the HTML that
# RecycleBinManagement makes. Only the server is a stand-in. It checks that:
#  - each post has one ID and goes to the endpoint of its type;
#  - a restore starts with the newest deletion, and tries what was refused with
#    400 or 409 again as long as the last pass restored something;
#  - Stop, Cancel and a server that does not answer send nothing more;
#  - a row that the user may not change is named and not posted;
#  - one message says what happened, with each reason and each restore note;
#  - the dialog names each row, also one that a search hides;
#  - a name with a tag is text;
#  - $.apiCall() and $.postInTurn() do for the other pages what they did.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node, php or jsdom missing the test FAILS if CI is
# set, and prints SKIP otherwise.
#
# Usage: bash tests/recently-deleted-bulk-js.test.sh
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

FOG_TEST_ROOT="$ROOT" php >"$WORK/page.html" 2>"$WORK/errors" <<'PHPEOF'
<?php
require_once getenv('FOG_TEST_ROOT') . '/tests/lib/fog-test-harness.php';
FogTestHarness::boot('recently-deleted-bulk-js');
FogTestHarness::fakeDb();
FogTestHarness::setStatic('FOGPage', 'showhtml', true);
$user = (new \FOG\Items\User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_permCache', [3 => ['*']]);
$GLOBALS['node'] = 'recyclebin';
$GLOBALS['sub'] = 'list';
ob_start();
(new \FOG\Pages\RecycleBinManagement())->index();
$html = ob_get_clean();
while (ob_get_level()) {
    ob_end_clean();
}
echo $html;
PHPEOF

grep -q 'id="recycleBinPurge"' "$WORK/page.html" || {
    echo "FAIL: RecycleBinManagement drew no page"
    cat "$WORK/errors" "$WORK/page.html"
    exit 1
}

node - "$ROOT" "$WORK/page.html" <<'NODEEOF'
const fs = require('fs');
const path = require('path');
const [ROOT, PAGE] = process.argv.slice(2);
const JSDIR = path.join(ROOT, 'packages/web/management/js');

const jsdom = require(ROOT + '/tests/lib/find-jsdom.js')(ROOT);
if (!jsdom) {
  console.log((process.env.CI ? 'FAIL' : 'SKIP') + ': jsdom is not installed');
  process.exit(process.env.CI ? 1 : 0);
}
const html = fs.readFileSync(PAGE, 'utf8');

let failures = 0;
function same(name, want, got) {
  if (JSON.stringify(want) === JSON.stringify(got)) {
    console.log('ok  ' + name);
  } else {
    console.log('FAIL: ' + name + '\n      want ' + JSON.stringify(want) + '\n      got  ' + JSON.stringify(got));
    failures++;
  }
}
const settle = function(ms) {
  return new Promise(function(done) { setTimeout(done, ms || 40); });
};
const NO_ANSWER = 'The server gave no answer.';
const NOT_ALLOWED = 'You may not change this item, or its plugin is not installed.';
const TITLE = 'Recently Deleted';
const SHARED = 'recyclebin/recyclebin';
const MENU = 'ipxe/recentlydeleted';

/** A row of the list. more: what differs from a row that the user may change. */
function row(id, objectType, type, name, more) {
  return Object.assign({id: id, objectType: objectType, type: type, name: name, node: objectType,
    deletedAt: '2026-12-28 10:00:00', deletedBy: 'fog', retention: '30 days', restore: true, purge: true}, more);
}
const ROWS = [
  row(1, 'image', 'Image', 'Win11'),
  row(2, 'host', 'Host', 'PC-7'),
  row(3, 'pxemenuoptions', 'iPXE Menu', 'tools'),
  row(4, 'storagegroup', 'Storage Group', 'Annex', {restore: false, purge: false}),
  row(5, 'group', 'Group', '<b>Lab</b>')
];

/** The page, with every request that it sends. fade: the dialog fades, as in a browser. */
async function open(rows, fade) {
  const dom = new jsdom.JSDOM('<!doctype html><body><input type="hidden" id="pageLength" value="10">'
    + '<input type="hidden" id="scrollMode" value="paged">' + html + '</body>', {
    runScripts: 'outside-only',
    pretendToBeVisual: true,
    virtualConsole: new jsdom.VirtualConsole(),
    url: 'https://fog.example/fog/management/index.php?node=recyclebin'
  });
  const win = dom.window;
  win.Pace = {track: function(fn) { fn(); }, ignore: function(fn) { fn(); }};
  // jsdom loads no stylesheet, and Bootstrap reads the length of the fade here.
  const styleOf = win.getComputedStyle.bind(win);
  win.getComputedStyle = function(el, pseudo) {
    const style = styleOf(el, pseudo);
    return !fade || !el.matches('.modal, .modal-dialog, .modal-backdrop') ? style : new Proxy(style, {
      get: function(from, key) {
        const value = {transitionDuration: '0.2s', transitionDelay: '0s'}[key] || from[key];
        return typeof value === 'function' ? value.bind(from) : value;
      }
    });
  };
  const run = function(rel) {
    win.eval(fs.readFileSync(path.join(JSDIR, rel), 'utf8'));
  };
  ['jquery.min.js', 'bootstrap5.bundle.min.js', 'moment.min.js', 'datatables.min.js', 'dataTables.dateTime.min.js',
    'fog/fog.conditional.fields.js', 'fog/fog.common.js'].forEach(run);
  const $ = win.$;
  // rows is what the server has: a success takes the row out of it.
  const page = {win: win, $: $, rows: JSON.parse(JSON.stringify(rows || ROWS)), sent: [], toasts: [], api: [], loads: []};
  $.fx.off = true;
  $.notifyFromAPI = function(answer, jqXHR) { page.api.push([jqXHR.status, answer && (answer.msg || answer.error)]); };
  $.notify = function(title, text, type, stay) { page.toasts.push([title, text, type, !!stay]); };
  $.ajaxTransport('+*', function(request) {
    return {
      send: function(headers, complete) {
        const at = /node=(\w+)&sub=(\w+)/.exec(request.url) || [];
        const data = new URLSearchParams(request.data || '');
        const reply = function(status, answer) {
          complete(status, 'x', {text: typeof answer === 'string' ? answer : JSON.stringify(answer)},
            'Content-Type: ' + (typeof answer === 'string' ? 'text/html' : 'application/json'));
        };
        if (at[2] === 'recyclebinlist') {
          page.loads.push(data.get('type'));
          setTimeout(function() { reply(200, {data: page.rows}); }, 1);
          return;
        }
        if (!/(restore|purge)$/.test(at[2] || '')) {
          setTimeout(function() { reply(200, {}); }, 1);
          return;
        }
        page.sent.push({
          to: at[1] + '/' + at[2],
          ids: data.getAll('remitems[]').map(Number),
          reply: reply,
          drop: function() { complete(0, 'error', {}, ''); }
        });
      },
      abort: function() {}
    };
  });
  run('fog/recyclebin/fog.recyclebin.list.js');
  page.api_ = function() { return $('#dataTable').DataTable(); };
  page.last = function() { return page.sent[page.sent.length - 1]; };
  // The ID of each post, in order. More than one ID in a post shows as a list.
  page.ids = function() { return page.sent.map(function(one) { return one.ids.length === 1 ? one.ids[0] : one.ids; }); };
  // Answers the open post. A success has the text of its endpoint.
  page.ok = function(more) {
    const one = page.last(), item = page.rows.find(function(r) { return r.id === one.ids[0]; });
    page.rows = page.rows.filter(function(r) { return r !== item; });
    one.reply(200, Object.assign(one.to === MENU + 'restore'
      ? {msg: 'Restored ' + item.name + '.', title: 'Restored'}
      : {msg: 'done', title: 'x', notesTitle: 'Restore notes', skipped: [], defaultOff: []}, more));
  };
  page.no = function(status, error) { page.last().reply(status, {error: error}); };
  // A real click: jQuery's trigger() also runs the handlers of a button that is off.
  page.click = function(sel) { $(sel)[0].click(); };
  page.tick = async function(ids) {
    ids.forEach(function(id) { $('#dataTable tbody tr#' + id).children().first().trigger('click'); });
    await settle(10);
  };
  page.ticked = function() {
    return page.api_().rows({selected: true}).data().toArray().map(function(r) { return r.id; }).sort(function(a, b) { return a - b; });
  };
  page.shown = function() {
    return $('#dataTable tbody tr').toArray().map(function(tr) { return Number(tr.id); }).sort(function(a, b) { return a - b; });
  };
  // Whether Delete permanently and Restore selected are on.
  page.on = function() { return ['#recycleBinPurge', '#recycleBinRestore'].map(function(sel) { return !$(sel).prop('disabled'); }); };
  page.stop = function() { return $('.btn-actionbox button').filter(function() { return $(this).text() === 'Stop'; }); };
  page.items = function() { return $('#recycleBinPurgeList li').toArray().map(function(li) { return $(li).text(); }); };
  page.dialog = function() { return $('#recycleBinPurgeModal').hasClass('show'); };
  // The first rows come after a few requests. The hint is the last thing set.
  for (let i = 0; i < 500 && !(page.loads.length && $('#recycleBinRestore').attr('title')); i++) {
    await settle(10);
  }
  return page;
}
/** Ticks the rows and starts a restore. */
async function restoring(rows, ids) {
  const p = await open(rows);
  await p.tick(ids);
  p.click('#recycleBinRestore');
  return p;
}
/** Ticks the rows, opens the dialog and confirms it. */
async function purging(rows, ids) {
  const p = await open(rows);
  await p.tick(ids);
  p.click('#recycleBinPurge');
  await settle();
  p.click('#confirmRecycleBinPurge');
  return p;
}

(async function() {
  // ------------------------------------------------------------- the buttons
  let p = await open();
  same('nothing ticked: both buttons are off, with the hint', [[false, false], 'Select one or more rows first'],
    [p.on(), p.$('#recycleBinRestore').attr('title')]);
  same('the button row is directly in the card body, as the stylesheet needs it', 1, p.$('.card-body > .btn-actionbox').length);
  same('a tag in a name is text in the table', 0, p.$('#dataTable tbody b').length);
  await p.tick([4]);
  same('a row that the user may not change turns nothing on', [false, false], p.on());
  await p.tick([1]);
  same('a click on a second row adds it, and one row that may change turns both on', [[1, 4], [true, true]], [p.ticked(), p.on()]);
  p = await open([row(1, 'x', 'X', 'x', {restore: false})]);
  await p.tick([1]);
  same('a row with no plugin can only be deleted', [true, false], p.on());

  // ------------------------------------------------------- a restore, no fault
  p = await restoring(ROWS, [1, 2, 3, 5]);
  same('a restore asks nothing, and sends one post', [1, [5]], [p.sent.length, p.last().ids]);
  same('the buttons are off, and Stop is there', [[false, false], 1, '0 of 4'],
    [p.on(), p.stop().length, p.stop().prev().text()]);
  p.click('#recycleBinRestore');
  same('a second click sends nothing', 1, p.sent.length);
  p.ok();
  p.ok();
  same('the count follows', '2 of 4', p.stop().prev().text());
  p.ok();
  p.ok();
  await settle();
  same('one ID for each post, the newest deletion first', [5, 3, 2, 1], p.ids());
  same('each row goes to the endpoint of its type', [SHARED + 'restore', MENU + 'restore', SHARED + 'restore', SHARED + 'restore'],
    p.sent.map(function(one) { return one.to; }));
  same('one message, and it does not stay', [[TITLE, 'Restored: 4 items.', 'success', false]], p.toasts);
  same('no message for each answer', [], p.api);
  same('the table loads again, Stop is gone and nothing is ticked', [2, 0, [4], [], [false, false]],
    [p.loads.length, p.stop().length, p.shown(), p.ticked(), p.on()]);

  p = await restoring(ROWS, [2]);
  p.ok();
  same('one item', 'Restored: 1 item.', p.toasts[0][1]);

  // ---------------------------------------------- not allowed, refused, notes
  p = await restoring(ROWS, [1, 2, 4]);
  p.ok({skipped: ['The image #1 it named no longer exists.'], defaultOff: ['Host #2 (x) was restored without the default printer flag.']});
  p.no(403, 'Permission denied.');
  await settle();
  same('a row that the user may not change gets no post, and a 403 is not tried again', [2, 1], p.ids());
  same('the message has each refused row with its type and reason, then the notes with the name in front', [[TITLE, [
    'Restored: 1 item.',
    'Image Win11: Permission denied.',
    'Storage Group Annex: ' + NOT_ALLOWED,
    'PC-7: The image #1 it named no longer exists.',
    'PC-7: Host #2 (x) was restored without the default printer flag.'
  ].sort().join('\n'), 'warning', true]], p.toasts.map(function(one) {
    return [one[0], one[1].split('\n').sort().join('\n'), one[2], one[3]];
  }));
  same('the count is first and the notes are last', ['Restored: 1 item.', 'PC-7: The image #1 it named no longer exists.',
    'PC-7: Host #2 (x) was restored without the default printer flag.'],
  p.toasts[0][1].split('\n').filter(function(line, i) { return i === 0 || i > 2; }));
  same('the refused rows stay ticked, and the buttons follow them', [[1, 4], [true, true]], [p.ticked(), p.on()]);

  p = await restoring(ROWS, [3]);
  p.ok({msg: 'Restored tools. It is not the default item, because another item is now the default.'});
  same('the note of a menu item is in its message', ['Restored: 1 item.\ntools: It is not the default item, because another item is now the default.', 'warning', true],
    p.toasts[0].slice(1));

  p = await restoring(ROWS, [3]);
  p.ok({msg: 'Restored tools. It is not the default item, because another item is now the default. Saved plugin rows that were not restored: 1.'});
  same('two notes of a menu item are both in its message', ['Restored: 1 item.\ntools: It is not the default item, because another item is now the default. Saved plugin rows that were not restored: 1.', 'warning', true],
    p.toasts[0].slice(1));

  p = await restoring(ROWS, [5, 2, 1]);
  p.no(500, '<i>No</i>');
  p.last().reply(200, '<html>sign in</html>');
  p.ok();
  await settle();
  same('a 500 is not tried again, and an answer that cannot be read is no success',
    [[5, 2, 1], ['Group <b>Lab</b>: <i>No</i>', 'Host PC-7: ' + NO_ANSWER, 'Restored: 1 item.'], [2, 5]],
    [p.ids(), p.toasts[0] && p.toasts[0][1].split('\n').sort(), p.ticked()]);

  // -------------------------------------------------------- the second pass
  p = await restoring(ROWS, [1, 2, 3, 5]);
  p.no(409, 'first');
  p.no(400, 'parent');
  p.ok();
  p.no(404, 'gone');
  same('a 409 and a 400 are tried again in the same order, a 404 is not', [[5, 3, 2, 1, 5], '0 of 2'], [p.ids(), p.stop().prev().text()]);
  p.no(409, 'second');
  p.ok();
  p.no(409, 'third');
  await settle();
  same('again after a pass that worked, and not after one that did not', [5, 3, 2, 1, 5, 3, 5], p.ids());
  same('only the last reason shows', ['Group <b>Lab</b>: third', 'Image Win11: gone', 'Restored: 2 items.'], p.toasts[0][1].split('\n').sort());
  same('still one message', 1, p.toasts.length);

  p = await restoring(ROWS, [2, 5]);
  p.no(409, 'a');
  p.no(409, 'b');
  await settle();
  same('no second pass when nothing came back', [[5, 2], 1], [p.ids(), p.toasts.length]);

  // ------------------------------------------------------------------- Stop
  p = await restoring(ROWS, [1, 2, 5]);
  p.no(409, 'a');
  p.stop()[0].click();
  same('Stop waits for the open request', [[5, 2], 0, true], [p.ids(), p.toasts.length, p.stop().prop('disabled')]);
  p.ok();
  await settle();
  same('Stop: no more posts and no second pass', [5, 2], p.ids());
  same('and the message says what came back', ['Restored: 1 item.\nGroup <b>Lab</b>: a'], p.toasts.map(function(one) { return one[1]; }));
  same('the rows that were not sent stay ticked', [1, 5], p.ticked());

  p = await restoring(ROWS, [1, 2, 5]);
  p.no(409, 'a');
  p.no(409, 'b');
  p.ok();
  p.stop()[0].click();
  p.ok();
  await settle();
  same('Stop ends a second pass that runs', [[5, 2, 1, 5], 'Restored: 2 items.\nHost PC-7: b'], [p.ids(), p.toasts[0][1]]);

  // --------------------------------------------------------------- no answer
  p = await restoring(ROWS, [1, 2, 3, 5]);
  p.no(409, 'a');
  p.ok();
  p.last().drop();
  await settle();
  same('after no answer nothing more goes out, also no second pass', [5, 3, 2], p.ids());
  same('and the rows that were not sent are named', ['Group <b>Lab</b>: a', 'Host PC-7: ' + NO_ANSWER, 'Image Win11: ' + NO_ANSWER, 'Restored: 1 item.'],
    p.toasts[0][1].split('\n').sort());

  // -------------------------------------------------------------- the dialog
  p = await open();
  await p.tick([1, 2, 4, 5]);
  p.api_().search('PC-7').draw();
  same('a search hides three of the ticked rows', [2], p.shown());
  p.click('#recycleBinPurge');
  await settle();
  same('nothing is posted before the confirmation', [true, 0], [p.dialog(), p.sent.length]);
  same('the dialog names each row that goes, also the hidden ones, as text', ['Group <b>Lab</b>', 'Host PC-7', 'Image Win11'], p.items().sort());
  same('no tag in the list', 0, p.$('#recycleBinPurgeList b').length);
  same('the number on the button leaves out the row that is not allowed', 'Delete 3 items', p.$('#confirmRecycleBinPurge').text());
  same('the lines: undone, no scripts for a storage group that does not go, files for an image', [true, false, true], [
    p.$('#recycleBinPurgeModal').text().indexOf('This cannot be undone.') !== -1,
    !p.$('#recycleBinPurgeScripts').hasClass('d-none'), !p.$('#recycleBinPurgeFiles').hasClass('d-none')]);
  same('the text of the two lines', ['The scripts of a storage group are deleted too.',
    'Files that wait for this delete are removed from the storage nodes.'],
  [p.$('#recycleBinPurgeScripts').text(), p.$('#recycleBinPurgeFiles').text()]);
  p.click('#confirmRecycleBinPurge');
  p.click('#confirmRecycleBinPurge');
  same('one post at a time, and the dialog counts', [1, '0 of 3', true], [p.sent.length, p.$('#recycleBinPurgeProgress').text(), p.dialog()]);
  p.ok();
  p.no(409, 'no');
  same('the count follows, and a refusal does not stop the next', ['2 of 3', 3], [p.$('#recycleBinPurgeProgress').text(), p.sent.length]);
  p.ok();
  await settle();
  same('a permanent delete has no second pass', 3, p.sent.length);
  same('one ID for each post, to the endpoint for the delete', [[1, 1, 1], [SHARED + 'purge']],
    [p.sent.map(function(one) { return one.ids.length; }), Array.from(new Set(p.sent.map(function(one) { return one.to; })))]);
  same('the dialog closes, with one message that stays', [false, 1, 'Deleted permanently: 2 items.', 3, 'warning', true],
    [p.dialog(), p.toasts.length, p.toasts[0][1].split('\n')[0], p.toasts[0][1].split('\n').length, p.toasts[0][2], p.toasts[0][3]]);
  same('it names the row that is not allowed', true, p.toasts[0][1].indexOf('Storage Group Annex: ' + NOT_ALLOWED) !== -1);
  same('the search stays', 'PC-7', p.api_().search());

  p = await open([row(1, 'storagegroup', 'Storage Group', 'Annex'), row(2, 'host', 'Host', 'a'), row(3, 'snapin', 'Snapin', 's'),
    row(4, 'pxemenuoptions', 'iPXE Menu', 'm')]);
  const lines = async function(ids) {
    await p.tick(ids);
    p.click('#recycleBinPurge');
    await settle();
    const got = ['#recycleBinPurgeScripts', '#recycleBinPurgeFiles'].map(function(sel) { return !p.$(sel).hasClass('d-none'); });
    p.click('#cancelRecycleBinPurge');
    await settle();
    await p.tick(ids);
    return got;
  };
  same('a storage group: the scripts', [true, false], await lines([1]));
  same('a host: neither line', [false, false], await lines([2]));
  same('a snapin: the files', [false, true], await lines([3]));
  same('Cancel before the confirmation posts nothing and says nothing', [0, 0], [p.sent.length, p.toasts.length]);
  await p.tick([4]);
  p.click('#recycleBinPurge');
  await settle();
  same('one item on the button', 'Delete 1 item', p.$('#confirmRecycleBinPurge').text());
  p.click('#confirmRecycleBinPurge');
  same('a menu item goes to its own endpoint', [MENU + 'purge', [4]], [p.last().to, p.last().ids]);
  p.last().reply(200, {msg: '1 item(s) deleted permanently.', title: 'Deleted Menu Items'});
  await settle();
  same('and its answer is no note', ['Deleted permanently: 1 item.', 'success', false], p.toasts[0].slice(1));

  // ------------------------------------------------------ Cancel in the middle
  p = await purging(ROWS, [1, 2, 3]);
  p.click('#cancelRecycleBinPurge');
  await settle();
  same('Cancel closes the dialog, and the buttons wait for the open request', [false, [false, false], 0], [p.dialog(), p.on(), p.toasts.length]);
  p.ok();
  await settle();
  same('no more posts go out', 1, p.sent.length);
  same('the message says what was deleted', [[TITLE, 'Deleted permanently: 1 item.', 'success', false]], p.toasts);
  same('the rows that were not sent are still there, ticked', [4, 2], [p.shown().length, p.ticked().length]);

  p = await purging(ROWS, [1, 2]);
  p.last().drop();
  await settle();
  same('a delete with no answer sends nothing more, and names both rows', [1, ['Deleted permanently: 0 items.', 'Host PC-7: ' + NO_ANSWER, 'Image Win11: ' + NO_ANSWER]],
    [p.sent.length, p.toasts[0][1].split('\n').sort()]);

  // ------------------------------------------- a close while the dialog fades
  const closers = {
    'Cancel': function(q) { q.click('#cancelRecycleBinPurge'); },
    'Esc': function(q) {
      q.win.document.activeElement.dispatchEvent(new q.win.KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));
    },
    'a click beside the dialog': function(q) {
      ['mousedown', 'click'].forEach(function(type) {
        q.$('#recycleBinPurgeModal')[0].dispatchEvent(new q.win.MouseEvent(type, {bubbles: true}));
      });
    }
  };
  const modalOf = function(q) { return q.win.bootstrap.Modal.getInstance(q.$('#recycleBinPurgeModal')[0]); };
  const until = async function(test) {
    for (let i = 0; i < 300 && !test(); i++) {
      await settle(5);
    }
    return !!test();
  };
  // The dialog is on the screen and still fades in.
  const fadingIn = async function(q) {
    q.click('#recycleBinPurge');
    await until(function() { return q.$('#recycleBinPurgeModal').css('display') === 'block'; });
    return modalOf(q)._isTransitioning && q.dialog();
  };
  const isGone = function(q) {
    return until(function() { return q.$('#recycleBinPurgeModal').css('display') === 'none'; });
  };
  // trigger() also runs the handlers of a button that is off.
  const confirm = function(q) {
    q.click('#confirmRecycleBinPurge');
    q.$('#confirmRecycleBinPurge').trigger('click');
  };
  for (const how of Object.keys(closers)) {
    p = await open(ROWS, true);
    await p.tick([1, 2, 3]);
    await fadingIn(p);
    await until(function() { return !modalOf(p)._isTransitioning; });
    closers[how](p);
    same(how + ', and the dialog fades out: Confirm is off', [true, false, true],
      [modalOf(p)._isTransitioning, p.dialog(), p.$('#confirmRecycleBinPurge').prop('disabled')]);
    confirm(p);
    same(how + ', then Confirm in the fade-out: nothing is deleted', [true, 0], [await isGone(p), p.sent.length]);
    await fadingIn(p);
    same(how + ': Confirm is on when the dialog opens again', false, p.$('#confirmRecycleBinPurge').prop('disabled'));

    p = await open(ROWS, true);
    await p.tick([1, 2, 3]);
    same(how + ': the dialog fades in', true, await fadingIn(p));
    p.click('#confirmRecycleBinPurge');
    closers[how](p);
    p.ok();
    await isGone(p);
    same('Confirm, then ' + how + ' in the fade-in: no more posts, and the dialog closes', [1, 1, 'none'],
      [p.sent.length, p.toasts.length, p.$('#recycleBinPurgeModal').css('display')]);
  }
  for (const how of ['Cancel', 'Esc']) {
    p = await open(ROWS, true);
    await p.tick([1, 2, 3]);
    await fadingIn(p);
    closers[how](p);
    confirm(p);
    same(how + ' in the fade-in, then Confirm: nothing is deleted, and the dialog closes', [true, 0], [await isGone(p), p.sent.length]);
  }
  p = await open(ROWS, true);
  await p.tick([1]);
  await fadingIn(p);
  closers['a click beside the dialog'](p);
  await until(function() { return !modalOf(p)._isTransitioning; });
  same('the second click of a double click does not close the dialog', [true, false],
    [p.dialog(), p.$('#confirmRecycleBinPurge').prop('disabled')]);
  closers.Cancel(p);
  p.click('#recycleBinPurge');
  confirm(p);
  same('Delete permanently in the fade-out does not turn Confirm on', [true, 0], [await isGone(p), p.sent.length]);

  // The keyboard still reaches the page behind the dialog while it fades in.
  const targets = function(q) { return q.sent.map(function(one) { return one.to; }); };
  p = await open(ROWS, true);
  await p.tick([1, 2]);
  await fadingIn(p);
  p.click('#recycleBinRestore');
  confirm(p);
  same('a restore behind the dialog, then Confirm: no delete beside it', [SHARED + 'restore'], targets(p));
  p = await open(ROWS, true);
  await p.tick([1, 2]);
  await fadingIn(p);
  p.click('#confirmRecycleBinPurge');
  p.$('#recycleBinRestore').trigger('click');
  same('Confirm, then Restore behind the dialog: no restore beside it', [[SHARED + 'purge'], 0], [targets(p), p.stop().length]);

  // --------------------------------------------------------- the filter, 90 rows
  const many = [];
  for (let i = 1; i <= 90; i++) {
    many.push(row(i, 'host', 'Host', 'pc-' + i, i === 90 ? {restore: false} : {}));
  }
  p = await open(many);
  p.$('#recycleBinType').append('<option value="host">Host</option>').val('host').trigger('change');
  await settle();
  p.api_().page(2).draw('page');
  p.click('.buttons-select-all');
  await settle();
  p.click('#recycleBinRestore');
  for (let i = 0; i < 89; i++) {
    p.ok();
  }
  await settle();
  same('90 rows: 89 posts and one message', [89, 1, 'Restored: 89 items.\nHost pc-90: ' + NOT_ALLOWED], [p.sent.length, p.toasts.length, p.toasts[0][1]]);
  same('the type filter stays', ['', 'host', 'host'], p.loads);
  p = await open(many);
  p.api_().page(2).draw('page');
  const first = Number(p.$('#dataTable tbody tr')[0].id);
  await p.tick([first]);
  p.click('#recycleBinRestore');
  p.ok();
  await settle();
  same('the page stays', 2, p.api_().page());

  // ---------------------------------------------------- the shared functions
  const calls = [];
  p.$.postInTurn(function(item) { return '?node=recyclebin&sub=x' + item + 'purge'; }, ['a', 'b', 'c'], function(item) { return {id: item}; },
    function(item, reason, answer, status) { calls.push([item, reason, answer, status]); }, function(refused) { calls.push(refused); }, true);
  p.last().reply(200, {msg: 'm'});
  p.last().reply(409, {error: 'no'});
  p.last().drop();
  same('$.postInTurn(): each() gets the answer and the status, and url can be a function', [
    ['a', '', {msg: 'm'}, 200], ['b', 'no', {error: 'no'}, 409], ['c', null, null, 0], [{row: 'b', reason: 'no'}, {row: 'c', reason: null}]
  ], calls);
  same('one address for each row', ['xapurge', 'xbpurge', 'xcpurge'], p.sent.slice(-3).map(function(one) { return one.to.split('/')[1]; }));
  same('quiet: no message for an answer', [], p.api);
  p.$.postInTurn('?node=recyclebin&sub=ypurge', ['a', 'b'], function() { return {}; }, function() {}, function() {});
  p.last().reply(200, {msg: 'm'});
  p.last().reply(409, {error: 'no'});
  same('without quiet each answer shows a message, as before', [[200, 'm'], [409, 'no']], p.api);
  const reasons = [];
  p.$.postInTurn('?node=recyclebin&sub=wpurge', ['a'], function() { return {}; },
    function(item, reason) { reasons.push(reason); }, function(refused) { reasons.push(refused[0].reason); }, true);
  p.last().reply(500, {error: 'Internal <b>.', code: 'server.internal', instance: 'urn:fog:request:0123abcd0123abcd0123abcd0123abcd'});
  same('the reason of an internal error has its reference (#4617)', ['Internal <b>.\nReference: 0123abcd0123abcd0123abcd0123abcd', 'Internal <b>.\nReference: 0123abcd0123abcd0123abcd0123abcd'], reasons);
  p.$.apiCall('post', '?node=recyclebin&sub=zpurge', {}, function(err, answer) { calls.push([err, answer]); }, undefined, true);
  p.last().reply(200, {msg: 'q'});
  same('a quiet $.apiCall() still calls back', [[null, {msg: 'q'}], 2], [calls[calls.length - 1], p.api.length]);

  console.log(failures ? failures + ' failed' : 'all passed');
  process.exit(failures ? 1 : 0);
}()).catch(function(e) {
  console.log('FAIL: ' + (e && e.stack || e));
  process.exit(1);
});
NODEEOF
