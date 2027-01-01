#!/bin/bash
#
# The user list turns several accounts, or their API access, on or off with one
# click.
#
# This EXECUTES fog.user.list.js with the real fog.common.js, jQuery,
# DataTables and Bootstrap on a DOM (jsdom), on the HTML that UserManagement
# makes. Only the server is a stand-in. It checks that:
#  - the buttons, and the arrow of their menu, are off with no ticked row and
#    while a run goes on;
#  - Disable selected and Turn off API access ask first, and the other two
#    start at once;
#  - there is one post for each user, one after the other;
#  - one message says what happened, with each refusal and each note;
#  - a refused user stays ticked, and the page, the search and the sort stay;
#  - Cancel, Esc and a server that does not answer send nothing more, also
#    while the dialog fades;
#  - a name with a tag is text.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node, php or jsdom missing the test FAILS if CI is
# set, and prints SKIP otherwise.
#
# Usage: bash tests/user-list-access-js.test.sh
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

# The list as a user with these permissions gets it.
page() {
    FOG_TEST_ROOT="$ROOT" FOG_TEST_PERMS="$1" php >"$WORK/$2" 2>"$WORK/errors" <<'PHPEOF'
<?php
require_once getenv('FOG_TEST_ROOT') . '/tests/lib/fog-test-harness.php';
FogTestHarness::boot('user-list-access-js');
FogTestHarness::fakeDb();
FogTestHarness::setStatic('FOGPage', 'showhtml', true);
$user = (new \FOG\Items\User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_permCache', [3 => explode(',', getenv('FOG_TEST_PERMS'))]);
$GLOBALS['node'] = 'user';
$GLOBALS['sub'] = 'list';
ob_start();
(new \FOG\Pages\UserManagement())->index();
$html = ob_get_clean();
while (ob_get_level()) {
    ob_end_clean();
}
echo $html;
PHPEOF
    grep -q 'id="dataTable"' "$WORK/$2" || {
        echo "FAIL: UserManagement drew no list for $1"
        cat "$WORK/errors" "$WORK/$2"
        exit 1
    }
}
page 'user.view,user.edit,user.delete' edit.html
page 'user.view,user.delete' view.html

node - "$ROOT" "$WORK/edit.html" "$WORK/view.html" <<'NODEEOF'
const fs = require('fs');
const path = require('path');
const [ROOT, EDIT, VIEW] = process.argv.slice(2);
const JSDIR = path.join(ROOT, 'packages/web/management/js');

const jsdom = require(ROOT + '/tests/lib/find-jsdom.js')(ROOT);
if (!jsdom) {
  console.log((process.env.CI ? 'FAIL' : 'SKIP') + ': jsdom is not installed');
  process.exit(process.env.CI ? 1 : 0);
}
const HTML = {edit: fs.readFileSync(EDIT, 'utf8'), view: fs.readFileSync(VIEW, 'utf8')};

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
const until = async function(test) {
  for (let i = 0; i < 300 && !test(); i++) {
    await settle(5);
  }
  return !!test();
};
const NO_ANSWER = 'The server gave no answer.';
const SELF = 'You cannot disable your own account.';
const BUTTONS = ['userEnable', 'userDisable', 'userApiOn', 'userApiOff'];

/** A row of the list, as the server sends it. */
function row(id, name) {
  return {id: id, name: name, display: name, api: '0', apionly: '0', disabled: '0',
    mainlink: '<a href="?node=user&sub=edit&id=' + id + '">user ' + id + '</a>'};
}
const ROWS = [row(1, 'anna'), row(2, 'ben'), row(3, 'carl'), row(4, '<b>dora</b>')];

/** The page, with every request that it sends. more.fade: the dialog fades, as in a browser. */
async function open(rows, more) {
  const opts = Object.assign({fade: false, html: HTML.edit, length: 10}, more);
  const errors = [];
  const quiet = new jsdom.VirtualConsole();
  quiet.on('jsdomError', function(e) { errors.push(String(e && e.message)); });
  const dom = new jsdom.JSDOM('<!doctype html><body><input type="hidden" id="pageLength" value="' + opts.length + '">'
    + '<input type="hidden" id="scrollMode" value="paged">' + opts.html + '</body>', {
    runScripts: 'outside-only',
    pretendToBeVisual: true,
    virtualConsole: quiet,
    url: 'https://fog.example/fog/management/index.php?node=user&sub=list'
  });
  const win = dom.window;
  win.Pace = {track: function(fn) { fn(); }, ignore: function(fn) { fn(); }};
  // jsdom loads no stylesheet, and Bootstrap reads the length of the fade here.
  const styleOf = win.getComputedStyle.bind(win);
  win.getComputedStyle = function(el, pseudo) {
    const style = styleOf(el, pseudo);
    return !opts.fade || !el.matches('.modal, .modal-dialog, .modal-backdrop') ? style : new Proxy(style, {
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
  // rows is what the server has. A list request gets one page of it.
  const page = {win: win, $: $, errors: errors, rows: JSON.parse(JSON.stringify(rows || ROWS)), sent: [], toasts: [], api: [], loads: []};
  $.fx.off = true;
  $.notifyFromAPI = function(answer, jqXHR) { page.api.push(jqXHR.status); };
  $.notify = function(title, text, type, stay) { page.toasts.push([title, text, type, !!stay]); };
  $.ajaxTransport('+*', function(request) {
    return {
      send: function(headers, complete) {
        const url = new URLSearchParams(request.url.split('?')[1] || '');
        const data = new URLSearchParams(request.data || '');
        const reply = function(status, answer) {
          complete(status, 'x', {text: typeof answer === 'string' ? answer : JSON.stringify(answer)},
            'Content-Type: ' + (typeof answer === 'string' ? 'text/html' : 'application/json'));
        };
        if (url.get('node') === 'user' && url.get('sub') === 'list') {
          const start = Number(data.get('start')), search = data.get('search[value]') || '';
          const match = page.rows.filter(function(r) { return r.name.indexOf(search) !== -1; });
          if (data.get('order[0][dir]') === 'desc') {
            match.reverse();
          }
          page.loads.push([start, search, data.get('order[0][dir]')]);
          setTimeout(function() {
            reply(200, {draw: Number(data.get('draw')), recordsTotal: page.rows.length, recordsFiltered: match.length,
              data: match.slice(start, start + Number(data.get('length')))});
          }, 1);
          return;
        }
        if (url.get('sub') !== 'access') {
          setTimeout(function() { reply(200, {}); }, 1);
          return;
        }
        page.sent.push({
          type: request.type,
          node: url.get('node'),
          id: Number(url.get('id')),
          body: request.data,
          reply: reply,
          drop: function() { complete(0, 'error', {}, ''); }
        });
      },
      abort: function() {}
    };
  });
  run('fog/user/fog.user.list.js');
  page.table = function() { return $('#dataTable').DataTable(); };
  page.last = function() { return page.sent[page.sent.length - 1]; };
  page.ids = function() { return page.sent.map(function(one) { return one.id; }); };
  page.ok = function(more) {
    page.last().reply(202, Object.assign({msg: 'User updated!', title: 'User Update Success'}, more));
  };
  page.no = function(status, error) { page.last().reply(status, {error: error, title: 'User Update Fail'}); };
  // A real click: jQuery's trigger() also runs the handlers of a button that is off.
  page.click = function(sel) { $(sel)[0].click(); };
  page.tick = async function(ids) {
    ids.forEach(function(id) { $('#dataTable tbody tr#' + id).children().first().trigger('click'); });
    await settle(10);
  };
  page.ticked = function() {
    return page.table().rows({selected: true}).data().toArray().map(function(r) { return r.id; }).sort(function(a, b) { return a - b; });
  };
  page.shown = function() { return $('#dataTable tbody tr').toArray().map(function(tr) { return Number(tr.id); }); };
  // The buttons that are on. 'menu' is the arrow.
  page.on = function() {
    return BUTTONS.concat('deleteSelected').filter(function(id) { return !$('#' + id).prop('disabled'); })
      .concat($('#userEnable').siblings('.dropdown-toggle-split').prop('disabled') ? [] : 'menu');
  };
  page.names = function() { return $('#userAccessList li').toArray().map(function(li) { return $(li).text(); }); };
  page.dialog = function() { return $('#userAccessModal').hasClass('show'); };
  page.progress = function() { return $('#userAccessProgress').text(); };
  await until(function() { return $('#dataTable tbody tr[id]').length && $('#deleteSelected').attr('title'); });
  return page;
}
const ALL = BUTTONS.concat('deleteSelected', 'menu');
/** Ticks the rows, clicks the button, and confirms when it asks. */
async function start(button, ids, rows, more) {
  const p = await open(rows, more);
  await p.tick(ids);
  p.click('#' + button);
  if (!p.$('#confirmUserAccess').hasClass('d-none')) {
    await settle();
    p.click('#confirmUserAccess');
  }
  return p;
}

(async function() {
  // ------------------------------------------------------------- the buttons
  let p = await open();
  same('nothing ticked: every button and the arrow are off, with the hint', [[], 'Select one or more rows first'],
    [p.on(), p.$('#userEnable').attr('title')]);
  await p.tick([1, 2]);
  same('two ticked rows: all are on', ALL, p.on());
  await p.tick([1, 2]);
  same('no ticked row again: all are off', [], p.on());
  p.$('#userEnable').trigger('click');
  same('and a click does nothing', [0, 0, false], [p.sent.length, p.toasts.length, p.dialog()]);

  // ------------------------------------------------- the dialog, and a refusal
  p = await open();
  await p.tick([1, 2, 3, 4]);
  p.click('#userDisable');
  await settle();
  same('Disable selected asks, and posts nothing', [true, 0, 'Disable selected', 'Disable selected'],
    [p.dialog(), p.sent.length, p.$('#userAccessTitle').text(), p.$('#confirmUserAccess').text()]);
  same('it names the users, and a tag in a name is text', [['anna', 'ben', 'carl', '<b>dora</b>'], 0],
    [p.names(), p.$('#userAccessModal b').length]);
  same('it says what happens', 'These users are signed out at their next request. Their API tokens stop until you enable the accounts again.',
    p.$('#userAccessQuestion').text());
  same('the list of names scrolls', 'auto', p.$('#userAccessList')[0].style.overflow);
  p.click('#confirmUserAccess');
  p.click('#confirmUserAccess');
  same('one post at a time, for the one user', [1, 'POST', 'user', 1, 'field=enabled&value=0'],
    [p.sent.length, p.last().type, p.last().node, p.last().id, p.last().body]);
  same('the dialog counts, and the buttons are off', ['0 of 4', true, []], [p.progress(), p.dialog(), p.on()]);
  p.no(400, SELF);
  p.ok();
  same('a refusal does not stop the next', ['2 of 4', [1, 2, 3]], [p.progress(), p.ids()]);
  p.rows.forEach(function(r) { r.disabled = r.id === 1 ? '0' : '1'; });
  p.ok();
  p.ok();
  await settle();
  same('one message with the names and the refusal, and it stays',
    [['Disable selected', 'Changed: ben, carl, <b>dora</b>.\nanna: ' + SELF, 'warning', true]], p.toasts);
  same('no message for each answer', [], p.api);
  same('the dialog closes, and the list shows the change', [false, 2, 3],
    [p.dialog(), p.loads.length, p.$('#dataTable tbody td:last-child .text-bg-danger').length]);
  same('the refused user stays ticked, and the buttons are on', [[1], ALL], [p.ticked(), p.on()]);

  // --------------------------------------------------- the other three actions
  p = await open();
  await p.tick([2, 3]);
  p.click('#userEnable');
  same('Enable selected asks nothing', [1, 'field=enabled&value=1'], [p.sent.length, p.last().body]);
  await settle();
  same('it shows the names and the progress, with no question and no Confirm', [true, ['ben', 'carl'], '0 of 2', true, true, 'Enable selected'],
    [p.dialog(), p.names(), p.progress(), p.$('#userAccessQuestion').hasClass('d-none'), p.$('#confirmUserAccess').hasClass('d-none'),
      p.$('#userAccessTitle').text()]);
  p.$('#userEnable, #userDisable, #confirmUserAccess').trigger('click');
  same('another click sends nothing', 1, p.sent.length);
  p.ok();
  p.ok();
  await settle();
  same('all changed: the message does not stay, and nothing is ticked', [['Enable selected', 'Changed: ben, carl.', 'success', false], [], [], false],
    [p.toasts[0], p.ticked(), p.on(), p.dialog()]);
  await p.tick([2]);
  p.click('#userDisable');
  await settle();
  same('the next action has its question and its Confirm', [true, false, false, 2],
    [p.dialog(), p.$('#userAccessQuestion').hasClass('d-none'), p.$('#confirmUserAccess').prop('disabled'), p.sent.length]);

  p = await start('userApiOn', [2, 3]);
  same('Turn on API access asks nothing', [1, 'field=api&value=1'], [p.sent.length, p.last().body]);
  p.ok({notes: ['HQ does not allow it.', 'A <i>second</i> one.']});
  p.ok({notes: []});
  await settle();
  same('the notes have the name of the user, and the message is a warning that stays',
    [['Turn on API access', 'Changed: ben, carl.\nben: HQ does not allow it.\nben: A <i>second</i> one.', 'warning', true]], p.toasts);
  same('a user with a note is changed, so nothing stays ticked', [], p.ticked());

  p = await open();
  await p.tick([2]);
  p.click('#userApiOff');
  await settle();
  same('Turn off API access asks', [0, 'Turn off API access', true],
    [p.sent.length, p.$('#confirmUserAccess').text(), p.$('#userAccessQuestion').text().indexOf('API access stays off when a directory user signs in again.') !== -1]);
  p.click('#confirmUserAccess');
  same('and posts the setting', 'field=api&value=0', p.last().body);
  p.no(403, 'no');
  await settle();
  same('nobody changed: only the refusal', ['Turn off API access', 'ben: no', 'warning', true], p.toasts[0]);

  // -------------------------------------------------------- 30 users, the view
  const many = [];
  for (let i = 1; i <= 90; i++) {
    many.push(row(i, 'user-' + i));
  }
  p = await open(many, {length: 30});
  p.table().order([0, 'desc']).search('user-').draw();
  await settle();
  p.table().page(1).draw('page');
  await settle();
  const second = p.shown();
  p.click('.buttons-select-all');
  await settle();
  p.click('#userEnable');
  for (let i = 0; i < 30; i++) {
    p.sent[i].id === 45 ? p.no(400, 'no') : p.ok();
  }
  await settle();
  same('30 users: 30 posts and one message', [second, 1, 2], [p.ids(), p.toasts.length, p.toasts[0][1].split('\n').length]);
  same('the page, the search and the sort stay', [[30, 'user-', 'desc'], second, 1], [p.loads[p.loads.length - 1], p.shown(), p.table().page()]);
  same('the refused user stays ticked', [45], p.ticked());

  // ------------------------------------------------------- Cancel, no answer
  p = await start('userDisable', [1, 2, 3]);
  p.ok();
  p.click('#cancelUserAccess');
  await settle();
  same('Cancel closes the dialog, and the buttons wait for the open request', [false, [], 0], [p.dialog(), p.on(), p.toasts.length]);
  p.$('#userEnable').trigger('click');
  same('no other run starts beside it', [2, false], [p.sent.length, p.dialog()]);
  p.ok();
  await settle();
  same('no more posts go out, and the message says who was changed', [[1, 2], [['Disable selected', 'Changed: anna, ben.', 'success', false]]],
    [p.ids(), p.toasts]);
  same('a user who was not sent stays ticked', [[3], ALL], [p.ticked(), p.on()]);

  p = await open();
  await p.tick([1]);
  p.click('#userDisable');
  await settle();
  p.click('#cancelUserAccess');
  p.$('#confirmUserAccess').trigger('click');
  await settle();
  same('Cancel before Confirm: nothing is sent and the tick stays', [0, 0, [1], ALL], [p.sent.length, p.toasts.length, p.ticked(), p.on()]);

  p = await start('userApiOff', [1, 2, 3, 4]);
  p.ok();
  p.last().drop();
  await settle();
  same('after no answer nothing more goes out, and the rest is named', [[1, 2],
    'Changed: anna.\nben: ' + NO_ANSWER + '\ncarl: ' + NO_ANSWER + '\n<b>dora</b>: ' + NO_ANSWER, [2, 3, 4]],
  [p.ids(), p.toasts[0][1], p.ticked()]);

  p = await start('userEnable', [1, 2]);
  p.last().reply(200, '<html>sign in</html>');
  p.last().reply(500, '<html>error</html>');
  await settle();
  same('an answer that cannot be read is no success', ['anna: ' + NO_ANSWER + '\nben: ' + NO_ANSWER, 'warning'], p.toasts[0].slice(1, 3));

  // ------------------------------------------- a close while the dialog fades
  const closers = {
    'Cancel': function(q) { q.click('#cancelUserAccess'); },
    'Esc': function(q) {
      q.win.document.activeElement.dispatchEvent(new q.win.KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));
    },
    'a click beside the dialog': function(q) {
      ['mousedown', 'click'].forEach(function(type) {
        q.$('#userAccessModal')[0].dispatchEvent(new q.win.MouseEvent(type, {bubbles: true}));
      });
    }
  };
  const FADE = {fade: true};
  const modalOf = function(q) { return q.win.bootstrap.Modal.getInstance(q.$('#userAccessModal')[0]); };
  // The dialog is on the screen and still fades in.
  const fadingIn = async function(q, button) {
    q.click('#' + button);
    await until(function() { return q.$('#userAccessModal').css('display') === 'block'; });
    return modalOf(q)._isTransitioning && q.dialog();
  };
  const isOpen = function(q) { return until(function() { return !modalOf(q)._isTransitioning; }); };
  const isGone = function(q) {
    return until(function() { return q.$('#userAccessModal').css('display') === 'none'; });
  };
  // trigger() also runs the handlers of a button that is off.
  const confirm = function(q) {
    q.click('#confirmUserAccess');
    q.$('#confirmUserAccess').trigger('click');
  };
  for (const how of Object.keys(closers)) {
    p = await open(ROWS, FADE);
    await p.tick([1, 2, 3]);
    await fadingIn(p, 'userDisable');
    await isOpen(p);
    closers[how](p);
    same(how + ', and the dialog fades out: Confirm is off', [true, false, true],
      [modalOf(p)._isTransitioning, p.dialog(), p.$('#confirmUserAccess').prop('disabled')]);
    confirm(p);
    p.click('#userEnable');
    same(how + ', then Confirm and Enable selected in the fade-out: nothing is sent', [true, 0], [await isGone(p), p.sent.length]);
    await fadingIn(p, 'userDisable');
    same(how + ': Confirm is on when the dialog opens again', false, p.$('#confirmUserAccess').prop('disabled'));

    p = await open(ROWS, FADE);
    await p.tick([1, 2, 3]);
    same(how + ': the dialog fades in', true, await fadingIn(p, 'userDisable'));
    p.click('#confirmUserAccess');
    closers[how](p);
    p.ok();
    await isGone(p);
    same('Confirm, then ' + how + ' in the fade-in: no more posts, and the dialog closes', [1, 1, 'none'],
      [p.sent.length, p.toasts.length, p.$('#userAccessModal').css('display')]);

    p = await open(ROWS, FADE);
    await p.tick([1, 2, 3]);
    await fadingIn(p, 'userEnable');
    await isOpen(p);
    closers[how](p);
    p.ok();
    await isGone(p);
    same('Enable selected, then ' + how + ' in the open dialog: no more posts', [1, 'Changed: anna.'], [p.sent.length, p.toasts[0][1]]);
  }
  for (const how of ['Cancel', 'Esc']) {
    p = await open(ROWS, FADE);
    await p.tick([1, 2, 3]);
    await fadingIn(p, 'userDisable');
    closers[how](p);
    confirm(p);
    same(how + ' in the fade-in, then Confirm: nothing is sent, and the dialog closes', [true, 0], [await isGone(p), p.sent.length]);

    p = await open(ROWS, FADE);
    await p.tick([1, 2, 3]);
    await fadingIn(p, 'userEnable');
    closers[how](p);
    p.ok();
    same('Enable selected, then ' + how + ' in the fade-in: no more posts, and the dialog closes', [true, 1, 1],
      [await isGone(p), p.sent.length, p.toasts.length]);
  }
  p = await open(ROWS, FADE);
  await p.tick([1, 2]);
  await fadingIn(p, 'userDisable');
  closers['a click beside the dialog'](p);
  await isOpen(p);
  same('the second click of a double click on Disable does not close the dialog', [true, false],
    [p.dialog(), p.$('#confirmUserAccess').prop('disabled')]);
  p = await open(ROWS, FADE);
  await p.tick([1, 2]);
  await fadingIn(p, 'userEnable');
  closers['a click beside the dialog'](p);
  p.ok();
  p.ok();
  same('the second click of a double click on Enable does not stop the run', [[1, 2], 'Changed: anna, ben.'], [p.ids(), p.toasts[0][1]]);
  same('a run that ends in the fade-in closes the dialog', true, await isGone(p));
  await settle();
  await p.tick([1]);
  await fadingIn(p, 'userDisable');
  await isOpen(p);
  same('and the dialog opens again and stays', [true, false], [p.dialog(), p.$('#confirmUserAccess').prop('disabled')]);

  // The keyboard still reaches the page behind the dialog while it fades in.
  p = await open(ROWS, FADE);
  await p.tick([1, 2]);
  await fadingIn(p, 'userDisable');
  p.click('#userEnable');
  same('Enable behind the question of Disable: nothing starts, and the question stays', [0, 'Disable selected', false],
    [p.sent.length, p.$('#userAccessTitle').text(), p.$('#userAccessQuestion').hasClass('d-none')]);
  p.click('#confirmUserAccess');
  p.$('#userApiOn').trigger('click');
  same('Confirm, then Turn on API access behind the dialog: one run', ['field=enabled&value=0'], p.sent.map(function(one) { return one.body; }));

  // -------------------------------------------------- a user who may not edit
  p = await open(ROWS, {html: HTML.view});
  await p.tick([1]);
  same('without user.edit: the list works, with Delete selected alone', [0, 4, false, []],
    [p.$('#userEnable, #userAccessModal').length, p.shown().length, p.$('#deleteSelected').prop('disabled'), p.errors]);
  p.win.document.body.dispatchEvent(new p.win.KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));
  same('and Esc does nothing', [], p.errors);

  console.log(failures ? failures + ' failed' : 'all passed');
  process.exit(failures ? 1 : 0);
}()).catch(function(e) {
  console.log('FAIL: ' + (e && e.stack || e));
  process.exit(1);
});
NODEEOF
