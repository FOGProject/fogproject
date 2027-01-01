#!/bin/sh
#
# "Saved for you" in the Preferences dialog (#3975), in the browser.
#
# THE RULE. Each row has a button that deletes its keys, one request for each
# key. A delete waits for a write of the same key that is in flight, and takes
# the place of one that waits. From the first reset on, no table stores its
# layout, and the page loads again when the dialog closes, but never while a
# delete still waits. A delete that fails shows an error, and its row stays.
#
# This EXECUTES fog.common.js, fog.notices.js, theme.js and fog.savedprefs.js on
# the dialog of the page shell (jsdom), with the real jQuery and Bootstrap. Only
# the network is replaced: a small server in the test holds the preferences, and
# a request waits when the test holds it.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node or jsdom missing the test FAILS if CI is set, and
# prints SKIP otherwise.
#
# Usage: sh tests/saved-prefs-dialog.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u

ROOT="$(cd "$(dirname "$0")/.." && pwd)"

if [ ! -f "$ROOT/packages/web/management/js/fog/fog.savedprefs.js" ]; then
    echo "FAIL: js/fog/fog.savedprefs.js does not exist"
    exit 1
fi
if ! command -v node >/dev/null 2>&1; then
    if [ -n "${CI:-}" ]; then
        echo "FAIL: node is not installed"
        exit 1
    fi
    echo "SKIP: node is not installed"
    exit 0
fi

node - "$ROOT" <<'NODEEOF'
const fs = require('fs');
const path = require('path');
const ROOT = process.argv[2];
const WEB = path.join(ROOT, 'packages/web/management');

const jsdom = require(ROOT + '/tests/lib/find-jsdom.js')(ROOT);
if (!jsdom) {
  console.log((process.env.CI ? 'FAIL' : 'SKIP') + ': jsdom is not installed');
  process.exit(process.env.CI ? 1 : 0);
}

let failures = 0;
function check(name, cond, got) {
  console.log((cond ? 'ok  ' : 'FAIL: ') + name + (cond || got === undefined ? '' : ' (got ' + got + ')'));
  failures += cond ? 0 : 1;
}
const src = function(rel) { return fs.readFileSync(path.join(WEB, 'js', rel), 'utf8'); };
const pause = function(ms) { return new Promise(function(done) { setTimeout(done, ms); }); };
// Waits for something to become true, so that a slow machine does not fail.
const until = async function(ready) {
  for (let i = 0; i < 400 && !ready(); i++) {
    await pause(10);
  }
  await pause(10);
};

// The dialog and the notices as the page shell writes them, with their texts.
const shell = fs.readFileSync(path.join(WEB, 'other/index.php'), 'utf8');
const plain = function(html) {
  // The text of a tag that prints one, nothing for the other tags.
  return html.replace(/<\?(php|=)([\s\S]*?)\?>/g, function(tag, kind, code) {
    return '=' === kind ? (code.match(/'([^']*)'/) || ['', ''])[1] : '';
  });
};
const cut = function(from, to) {
  const start = shell.indexOf(from);
  return plain(shell.slice(start, shell.indexOf(to, start)));
};
const dialog = cut('<div class="modal fade" id="prefsModal"', '<?php\n        // No-role warning');
const bar = cut('<div id="fog-notices"', '<div id="ajaxPageWrapper">');

const NETWORK = `
  jQuery.ajaxTransport('+*', function(options) {
    return {
      send: function(headers, complete) {
        window.arrive({url: options.url, type: options.type, data: options.data, done: false,
          answer: function(status, body) {
            this.done = true;
            complete(status, '', {text: JSON.stringify(body)}, 'Content-Type: application/json');
          }});
      },
      abort: function() {}
    };
  });`;

const API = '/fog/system/userpref/';

// Opens a page. opts.prefs is what the server holds, opts.groups the rows that
// the list shows for it: a row goes away with its last key.
async function open(opts) {
  const errors = [], reloads = [], sent = [];
  const quiet = new jsdom.VirtualConsole();
  quiet.on('jsdomError', function(e) {
    (/navigation/.test(e.message) ? reloads : errors).push(e.message);
  });
  const win = new jsdom.JSDOM('<!doctype html><html><body><input type="hidden" id="apiBase" value="/fog/">'
    + '<span id="themePref" data-theme-pref="dark"></span>' + dialog + bar
    + '<div id="ajaxPageWrapper"></div></body></html>', {
    runScripts: 'outside-only',
    pretendToBeVisual: true,
    virtualConsole: quiet,
    url: 'https://fog.example/fog/management/index.php?node=host&sub=list'
  }).window;
  const server = {prefs: Object.assign({}, opts.prefs), hold: null, fail: null, notices: []};

  const list = function() {
    const keys = Object.keys(server.prefs);
    const groups = (opts.groups || []).map(function(group) {
      const rows = group.rows.map(function(row) {
        const left = row.keys.filter(function(key) { return keys.includes(key); });
        return {id: row.name, name: row.name, note: row.note || '', keys: left};
      }).filter(function(row) { return row.keys.length; });
      return Object.assign({}, group, {rows: rows});
    }).filter(function(group) { return group.rows.length; });
    const settings = keys.some(function(key) { return /^display\./.test(key); });
    return {keys: keys, groups: groups, empty: !groups.length && !settings};
  };
  const respond = function(request) {
    if (server.fail && server.fail(request)) {
      request.answer(500, {error: 'The server said no', title: 'Error'});
      return;
    }
    if (/sub=savedprefs/.test(request.url)) {
      request.answer(200, list());
      return;
    }
    if (/sub=notices/.test(request.url)) {
      request.answer(200, {now: Math.floor(Date.now() / 1000), notices: server.notices.filter(function(notice) {
        return !server.prefs['notice.' + notice.key];
      })});
      return;
    }
    if (0 !== request.url.indexOf(API)) {
      request.answer(200, {});
      return;
    }
    const key = decodeURIComponent(request.url.slice(API.length));
    const value = 'POST' === request.type ? JSON.parse(request.data).value : '';
    if (value) {
      server.prefs[key] = value;
    } else if ('GET' !== request.type) {
      delete server.prefs[key];
    }
    request.answer(200, {key: key, value: server.prefs[key] || '', msg: 'success'});
  };
  win.arrive = function(request) {
    sent.push(request);
    if (!(server.hold && server.hold(request))) {
      setTimeout(function() { respond(request); }, 0);
    }
  };
  win.scrollTo = function() {};
  win.matchMedia = function() { return {matches: false, addEventListener: function() {}}; };
  win.eval('window.Pace = {track: function(fn) { fn(); }, ignore: function(fn) { fn(); }};');
  win.eval(src('jquery.min.js'));
  win.eval(NETWORK);
  win.eval(src('bootstrap5.bundle.min.js'));
  ['fog.common.js', 'fog.notices.js', 'fog.savedprefs.js', 'theme.js'].forEach(function(file) {
    win.eval(src('fog/' + file));
  });
  const $ = win.jQuery;
  // The options of the shell come from PHP loops: one choice for each select.
  [['#langSelect', 'fr'], ['#tzSelect', 'UTC'], ['#timeFormatSelect', 'iso']].forEach(function(pair) {
    $(pair[0]).html('<option value=""></option><option value="' + pair[1] + '"></option>');
  });
  Object.keys(opts.local || {}).forEach(function(key) { win.localStorage.setItem(key, opts.local[key]); });
  // The scripts bind their controls when the document is ready.
  await until(function() { return 'complete' === win.document.readyState; });
  await new Promise(function(done) { $(done); });

  const idle = function() { return sent.every(function(r) { return r.done; }); };
  const page = {
    win: win, $: $, errors: errors, server: server, sent: sent, respond: respond,
    settle: function() { return until(idle); },
    reloads: function() { return reloads.length; },
    show: async function() {
      $('#prefsModal').modal('show');
      await until(idle);
      await until(function() { return $('#prefsModal').hasClass('show'); });
    },
    close: async function() {
      $('#prefsModal').modal('hide');
      await until(function() { return 'none' === $('#prefsModal')[0].style.display; });
    },
    writes: function(type) {
      return sent.filter(function(r) { return r.type === type && 0 === r.url.indexOf(API); })
        .map(function(r) { return r.url.slice(API.length); });
    },
    button: function(name) {
      return $('#savedPrefsList li').filter(function() {
        return $(this).find('[id^=savedpref]').first().text() === name;
      }).find('button');
    },
    names: function() {
      return $('#savedPrefsList li [id^=savedpref]:not(button)').map(function() { return $(this).text(); }).get().join('|');
    },
    text: function() { return $('#savedPrefsList').text(); },
    toasts: function() { return $('.fog-toast').text(); },
    copies: function() { return Object.keys(win.localStorage).sort().join('|'); }
  };
  if (!opts.closed) {
    await page.show();
  }
  return page;
}

const hosts = {name: 'Hosts', keys: ['dt.host..dataTable', 'dt.host.list.dataTable', 'dt.host.list.dataTable.searchrow']};
const images = {name: 'Images', keys: ['dt.image.list.dataTable']};
const hiddenKey = {name: 'Stored secret key missing or wrong', note: 'permanently', keys: ['notice.stored-key']};
const log = {name: 'Lines and order', keys: ['logviewer.linesToShow', 'logviewer.reverseOrder']};
const odd = ['a b', '100%', 'x/y', '<b>z</b>', 'q?r#s+t'];
const GROUPS = [
  {id: 'notices', title: 'Hidden notices', button: 'Show again', rows: [hiddenKey]},
  {id: 'tables', title: 'Table layouts', button: 'Reset', rows: [hosts, images]},
  {id: 'log', title: 'Log viewer', button: 'Reset', rows: [log]},
  {id: 'other', title: 'Other', button: 'Reset', rows: odd.map(function(key) { return {name: key, keys: [key]}; })}
];
const full = function() {
  const prefs = {'display.theme': 'dark', 'display.language': 'fr', 'display.timezone': 'UTC',
    'display.timeformat': 'iso', 'notice.expired': '{}'};
  GROUPS.forEach(function(group) {
    group.rows.forEach(function(row) { row.keys.forEach(function(key) { prefs[key] = '1'; }); });
  });
  return prefs;
};
const local = {'dt.host.list.dataTable': '{}', 'dt.image.list.dataTable': '{}', 'dt.task.list.dataTable': '{}', keep: '1'};
const isPost = function(r) { return 'POST' === r.type; };
const isList = function(r) { return /sub=savedprefs/.test(r.url); };

(async function() {
  check('the dialog scrolls inside', /class="modal-dialog modal-dialog-scrollable"/.test(dialog));
  check('the page loads the script', /'js\/fog\/fog\.savedprefs\.js'/.test(
    fs.readFileSync(path.join(ROOT, 'packages/web/src/Base/Page.php'), 'utf8')));

  // ------------------------------------------------------------- the list
  let page = await open({prefs: full(), groups: GROUPS, closed: true});
  check('a closed dialog asks for nothing', 0 === page.sent.filter(isList).length);
  await page.show();
  check('the dialog asks when it opens', 1 === page.sent.filter(isList).length);
  check('each row shows its name as text',
    'Stored secret key missing or wrong|Hosts|Images|Lines and order|' + odd.join('|') === page.names(), page.names());
  check('with no markup from a key', 0 === page.$('#savedPrefsList b').length);
  check('a hidden notice says for how long', /permanently/.test(page.text()));
  const label = (page.button('Images').attr('aria-labelledby') || '').split(' ')
    .map(function(id) { return page.$('#' + id).text(); }).join(' ');
  check('a button is named after its row', 'Reset Images' === label, label);

  // ----------------------------------------------------------- Show again
  page = await open({prefs: full(), groups: GROUPS, closed: true});
  page.server.notices = [{key: 'stored-key', stamp: '1', level: 'danger', title: 'The key is wrong', text: 'x', link: null}];
  await page.show();
  check('the notice is hidden', '' === page.$('#fog-notices h4').text());
  page.button(hiddenKey.name).trigger('click');
  await page.settle();
  check('Show again deletes the choice', 'notice.stored-key' === page.writes('DELETE').join('|'), page.writes('DELETE').join('|'));
  check('the notice is back at once', 'The key is wrong' === page.$('#fog-notices h4').text());
  check('and its group is gone', !/Hidden notices/.test(page.text()));
  page.win.fogPrefStore('dt.host.list.dataTable', '{"a":1}');
  check('a table still stores its layout', 1 === page.writes('POST').length);
  await page.close();
  check('no reload after Show again', 0 === page.reloads());

  // ---------------------------------------------------------------- Reset
  page = await open({prefs: full(), groups: GROUPS, local: local});
  page.button('Hosts').trigger('click');
  page.win.fogPrefStore('dt.host.list.dataTable', '{"old":1}');
  page.win.fogPrefStore('dt.new.list.dataTable', '{"old":1}');
  await page.settle();
  check('Reset deletes each key of the row, once',
    hosts.keys.join('|') === page.writes('DELETE').join('|'), page.writes('DELETE').join('|'));
  check('and the copy in the browser', 'dt.image.list.dataTable|dt.task.list.dataTable|keep' === page.copies(), page.copies());
  check('the row is gone, the others stay', !/Hosts/.test(page.names()) && /Images/.test(page.names()), page.names());
  check('no table stores its layout from now on', 0 === page.writes('POST').length, page.writes('POST').join('|'));
  let told = false;
  page.win.fogPrefStore('dt.x.y.z', '1', function() { told = true; });
  check('a caller of such a store still hears back', told);
  page.win.fogPrefStore('logviewer.linesToShow', '100');
  check('another preference is still stored', 'logviewer.linesToShow' === page.writes('POST').join('|'));
  check('the page does not load again while the dialog is open', 0 === page.reloads());
  await page.close();
  check('it loads again when the dialog closes', 1 === page.reloads(), page.reloads());

  // ------------------------------------------------ a write that is in flight
  page = await open({prefs: full(), groups: GROUPS});
  page.server.hold = isPost;
  page.win.fogPrefStore('dt.image.list.dataTable', '{"one":1}');
  page.win.fogPrefStore('dt.image.list.dataTable', '{"two":2}');
  page.button('Images').trigger('click');
  await pause(40);
  check('the delete waits for the write in flight', 0 === page.writes('DELETE').length);
  page.respond(page.sent.filter(isPost)[0]);
  await page.settle();
  check('then it runs, and the write that waited is dropped',
    'dt.image.list.dataTable' === page.writes('DELETE').join('|') && 1 === page.writes('POST').length);
  check('the row is gone from the server', !('dt.image.list.dataTable' in page.server.prefs));

  // Show again deletes at once, so only the queue of the key holds it back.
  page = await open({prefs: full(), groups: GROUPS});
  page.server.hold = isPost;
  page.win.fogPrefStore('notice.stored-key', '{"one":1}');
  page.win.fogPrefStore('notice.stored-key', '{"two":2}');
  page.button(hiddenKey.name).trigger('click');
  await pause(40);
  check('Show again waits for a write of its key too', 0 === page.writes('DELETE').length);
  page.respond(page.sent.filter(isPost)[0]);
  await page.settle();
  check('and drops the one that waited', 'notice.stored-key' === page.writes('DELETE').join('|')
    && 1 === page.writes('POST').length && !('notice.stored-key' in page.server.prefs));

  // --------------------------- a layout stored after the list was drawn
  const early = full();
  delete early['dt.host..dataTable'];
  delete early['dt.host.list.dataTable'];
  delete early['dt.image.list.dataTable'];
  page = await open({prefs: early, groups: GROUPS});
  page.server.hold = isPost;
  page.win.fogPrefStore('dt.host.list.dataTable', '{"late":1}');
  page.button('Hosts').trigger('click');
  await pause(40);
  page.respond(page.sent.filter(isPost)[0]);
  await page.settle();
  check('Reset also deletes a layout that was still on its way',
    !Object.keys(page.server.prefs).some(function(key) { return /^dt\./.test(key); }), Object.keys(page.server.prefs).join('|'));
  page = await open({prefs: early, groups: GROUPS});
  page.server.prefs['dt.image.list.dataTable'] = '{"late":1}';
  page.$('#savedPrefsList button').filter(function() {
    return 'Reset all table layouts' === page.$(this).text();
  }).trigger('click');
  await page.settle();
  check('so does Reset all table layouts',
    !Object.keys(page.server.prefs).some(function(key) { return /^dt\./.test(key); }), Object.keys(page.server.prefs).join('|'));
  check('and nothing but layouts goes', 'a b' in page.server.prefs && 'display.theme' in page.server.prefs);

  // --------------------------- a second reset before the list is back
  page = await open({prefs: full(), groups: GROUPS});
  page.server.hold = function(request) {
    return isList(request) && page.writes('DELETE').length > 0;
  };
  page.button('a b').trigger('click');
  await until(function() { return page.sent.filter(isList).length === 3; });
  page.$('#savedPrefsList button').filter(function() {
    return 'Reset all table layouts' === page.$(this).text();
  }).trigger('click');
  await until(function() { return page.sent.filter(isList).length === 4; });
  page.respond(page.sent.filter(isList)[2]);
  await pause(40);
  check('an older list does not turn the buttons on while a reset runs',
    0 === page.$('#savedPrefs button:enabled').length && page.$('#tzSave').prop('disabled'),
    page.$('#savedPrefs button:enabled').length);
  page.server.hold = null;
  page.server.fail = isList;
  page.respond(page.sent.filter(isList)[3]);
  await page.settle();
  check('a reset that cannot read the list does not leave the old rows',
    !/a b/.test(page.names()) && /cannot be read/.test(page.text()), page.text());

  // ------------------------------------------------------------- odd keys
  page = await open({prefs: full(), groups: GROUPS});
  for (const key of odd) {
    page.button(key).trigger('click');
    await page.settle();
  }
  check('a key goes encoded, with its slash as it is',
    'a%20b|100%25|x/y|%3Cb%3Ez%3C/b%3E|q%3Fr%23s%2Bt' === page.writes('DELETE').join('|'), page.writes('DELETE').join('|'));
  check('and each one is deleted', !odd.some(function(key) { return key in page.server.prefs; }));

  // ------------------------------------------------- one delete that fails
  page = await open({prefs: full(), groups: GROUPS, local: local});
  page.server.fail = function(r) { return 'DELETE' === r.type && /host\.\.dataTable$/.test(r.url); };
  page.$('#savedPrefsList button').filter(function() {
    return 'Reset all table layouts' === page.$(this).text();
  }).trigger('click');
  await page.settle();
  check('Reset all table layouts deletes the keys of every table',
    hosts.keys.concat(images.keys).join('|') === page.writes('DELETE').join('|'), page.writes('DELETE').join('|'));
  check('and each layout in the browser', 'keep' === page.copies(), page.copies());
  check('a delete that fails shows the error', /The server said no/.test(page.toasts()), page.toasts());
  check('its row stays, the others are done', /Hosts/.test(page.names()) && !/Images/.test(page.names()), page.names());
  page.server.fail = null;
  page.button('Hosts').trigger('click');
  await page.settle();
  check('and it can be tried again', 'dt.host..dataTable' === page.writes('DELETE').pop() && !/Hosts/.test(page.names()));

  // ------------------------------------------------- Reset all preferences
  page = await open({prefs: full(), groups: GROUPS, local: local});
  check('the question is closed', page.$('#savedPrefsConfirm').hasClass('d-none'));
  page.$('#savedPrefsReset').trigger('click');
  const question = page.$('#savedPrefsQuestion').text();
  check('it asks first, and names what goes', !page.$('#savedPrefsConfirm').hasClass('d-none')
    && ['Theme', 'language', 'time zone', 'time format', 'table layout', 'hidden notice', 'log viewer'].every(function(what) {
      return question.includes(what);
    }), question);
  page.$('#savedPrefsCancel').trigger('click');
  await page.settle();
  check('Cancel deletes nothing', page.$('#savedPrefsConfirm').hasClass('d-none') && 0 === page.writes('DELETE').length);
  // Two rows that the list on the screen does not hold: one from another tab,
  // one still on its way.
  page.server.prefs['from.another.tab'] = '1';
  page.server.hold = isPost;
  page.win.fogPrefStore('dt.late.list.dataTable', '{}');
  page.$('#savedPrefsReset').trigger('click');
  page.$('#savedPrefsConfirmed').trigger('click');
  check('Save waits: it would load the page again', page.$('#tzSave').prop('disabled'));
  await page.close();
  await pause(40);
  check('the page does not load again while a delete waits', 0 === page.reloads() && 0 === page.writes('DELETE').length);
  page.respond(page.sent.filter(isPost)[0]);
  await page.settle();
  const left = Object.keys(page.server.prefs);
  check('no preference is left', 0 === left.length, left.join('|'));
  const deleted = page.writes('DELETE');
  const wanted = Object.keys(full()).length + 2;
  check('each key had one delete', deleted.length === new Set(deleted).size && wanted === deleted.length,
    deleted.length + ' of ' + wanted);
  check('each layout in the browser is gone, the rest stays',
    !/dt\./.test(page.copies()) && /keep/.test(page.copies()), page.copies());
  check('the controls show the server default', '' === page.$('#langSelect').val() && '' === page.$('#tzSelect').val()
    && '' === page.$('#timeFormatSelect').val()
    && 'light' === page.win.document.documentElement.getAttribute('data-bs-theme'));
  check('now the page loads again', 1 === page.reloads(), page.reloads());

  page = await open({prefs: full(), groups: GROUPS});
  page.server.fail = isList;
  page.$('#savedPrefsReset').trigger('click');
  page.$('#savedPrefsConfirmed').trigger('click');
  await page.settle();
  check('Reset all with no list deletes nothing and says so', 0 === page.writes('DELETE').length
    && /The server said no/.test(page.toasts()) && !page.$('#tzSave').prop('disabled'));

  // --------------------------------------------------------- nothing saved
  page = await open({prefs: {}, groups: GROUPS});
  check('with nothing saved it says so', 'Nothing is saved.' === page.text(), page.text());
  check('and there is nothing to reset', page.$('#savedPrefsReset').hasClass('d-none'));
  page = await open({prefs: {'display.theme': 'dark'}, groups: GROUPS});
  check('a theme alone can be reset', '' === page.text() && !page.$('#savedPrefsReset').hasClass('d-none'), page.text());

  // ----------------------------------------------- the list cannot be read
  page = await open({prefs: full(), groups: GROUPS, closed: true});
  page.server.fail = isList;
  await page.show();
  check('a list that cannot be read says so', 'The saved preferences cannot be read.' === page.text(), page.text());
  check('the settings are still read', 'fr' === page.$('#langSelect').val() && 'UTC' === page.$('#tzSelect').val()
    && 'iso' === page.$('#timeFormatSelect').val());
  page.$('[data-theme-choice="light"]')[0].click();
  page.$('#tzSelect').val('');
  page.$('#tzSave').trigger('click');
  await until(function() { return page.reloads() > 0; });
  check('and they still save', 'light' === page.server.prefs['display.theme'] && 'fr' === page.server.prefs['display.language']
    && !('display.timezone' in page.server.prefs) && 1 === page.reloads(), JSON.stringify(page.server.prefs));

  // ---------------------------------------------------------- many layouts
  const many = [], prefs = {};
  for (let i = 0; i < 200; i++) {
    many.push({name: 'Table ' + i, keys: ['dt.t' + i + '.list.dataTable']});
    prefs['dt.t' + i + '.list.dataTable'] = '1';
  }
  page = await open({prefs: prefs, groups: [{id: 'tables', title: 'Table layouts', button: 'Reset', rows: many}]});
  check('200 layouts are rows inside the part that scrolls',
    200 === page.$('#prefsModal .modal-body #savedPrefsList li').length);

  check('no script error', 0 === page.errors.length, page.errors.join('; '));
  console.log(failures ? failures + ' checks failed' : 'ok all checks passed');
  process.exit(failures ? 1 : 0);
})().catch(function(e) {
  console.log('FAIL: ' + e.stack);
  process.exit(1);
});
NODEEOF
