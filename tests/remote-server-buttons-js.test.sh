#!/bin/bash
#
# The buttons of a Remote FOG card (#4194): which ones it shows, which are in a
# menu, and what each one does.
#
# This EXECUTES the whole page script, fog.common.js, DataTables and Bootstrap on
# a real DOM (jsdom) with the real jQuery. Only the wire ($.ajax, $.apiCall) and the
# modals are stubbed.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node or jsdom missing the test FAILS if CI is set, and
# prints SKIP otherwise.
#
# Usage: sh tests/remote-server-buttons-js.test.sh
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

node - "$ROOT" <<'NODEEOF'
const fs = require('fs');
const root = process.argv[2];
const js = root + '/packages/web/management/js/';
const jsdom = require(root + '/tests/lib/find-jsdom.js')(root);
if (!jsdom) {
  const msg = 'jsdom was not found (set FOG_JSDOM_PATH, or npm install jsdom)';
  console.log((process.env.CI ? 'FAIL: ' : 'SKIP: ') + msg);
  process.exit(process.env.CI ? 1 : 0);
}
const read = file => fs.readFileSync(js + file, 'utf8');
const scripts = ['jquery.min.js', 'bootstrap5.bundle.min.js', 'moment.min.js', 'datatables.min.js',
  'dataTables.dateTime.min.js', 'fog/fog.common.js'].map(read);
const script = read('fog/remoteserver/fog.remoteserver.list.js');

let failures = 0;
function check(name, cond, got) {
  if (cond) {
    console.log('ok  ' + name);
  } else {
    console.log('FAIL: ' + name + (got === undefined ? '' : ' (got ' + got + ')'));
    failures++;
  }
}

const texts = {
  'edit': 'Edit', 'test': 'Test', 'delete-server': 'Delete server', 'pull-firmware': 'Pull firmware cache',
  'show-images': 'Show source images', 'show-groups': 'Show source groups', 'show-snapins': 'Show source snapins',
  'show-printers': 'Show source printers', 'hide-printers': 'Hide source printers',
  'hide-images': 'Hide source images', 'hide-groups': 'Hide source groups', 'hide-snapins': 'Hide source snapins',
  'apply-host-snapins': 'Apply host Snapin assignments', 'confirm-pin': 'Confirm pin',
  'confirm-new-pin': 'Confirm new pin', 'save-token': 'Save token and test', 'replace-token': 'Replace token', 'toggle-menu': 'Toggle Dropdown',
  'apply-sites': JSON.stringify([{id: 4, name: 'Site'}]),
  'states': JSON.stringify({pinNew: 'n', pinChanged: 'c', needsToken: 't', ready: 'r'})
};
const all = ['edit', 'delete', 'pick-snapin', 'map-printer', 'apply-host-snapins'];

// One page with one card. may: the rights the page gives. server: over a ready one.
function open(may, server) {
  const w = new jsdom.JSDOM('<!doctype html><body><div id="remoteserver-cards"></div>'
    + '<div class="modal" id="remoteserver-edit-modal"></div></body>', {
    runScripts: 'outside-only',
    url: 'http://localhost/fog/management/index.php?node=remoteserver&sub=list'
  }).window;
  w.Pace = {track: fn => fn(), ignore: fn => fn()};
  scripts.forEach(source => w.eval(source));
  const $ = w.$, cards = $('#remoteserver-cards'), page = {w, $, gets: [], posts: [], modals: []};
  Object.keys(texts).forEach(key => cards.attr('data-' + key, texts[key]));
  may.forEach(right => cards.attr('data-may-' + right, '1'));
  $.fn.modal = function(act) { page.modals.push([this, act]); return this; };
  $.notifyFromAPI = () => {};
  $.apiCall = (method, url, data, done) => { page.posts.push({url, data, done}); };
  const list = {data: [Object.assign({id: 7, name: 'n', url: 'u', state: 'r', canPullFirmware: true}, server)]};
  $.ajax = opts => {
    if (/sub=getRemoteServerList$/.test(opts.url || '')) {
      opts.success(list);
    } else if (/userpref/.test(opts.url || '')) {
      // The saved layout of a table: none.
      if (opts.success) {
        opts.success({});
      }
    } else {
      page.gets.push(opts);
    }
    return $.Deferred();
  };
  w.confirm = () => true;
  w.eval(script);
  page.btn = handler => $('.card-footer .remoteserver-' + handler);
  // The footer in markup order: "side color text > menu item, menu item".
  page.footer = () => $('.card-footer').children().get().map(node => {
    const group = $(node).is('.btn-group'), main = group ? $(node).children('button').first() : $(node);
    const side = $(node).is('.float-start') ? 'left' : $(node).is('.float-end') ? 'right' : 'none';
    return side + ' ' + (main.attr('class').match(/btn-(danger|primary|secondary)/) || [])[1] + ' ' + main.text()
      + (group ? ' > ' + $(node).find('.dropdown-menu > li > button.dropdown-item').get().map(i => $(i).text()).join(', ') : '');
  }).join(' | ');
  return page;
}
const drawn = (name, may, server, want) => {
  const got = open(may, server).footer();
  check(name, got === want, got);
};

const left = 'left danger Delete server | left secondary Edit > Replace token, Test';
const show = 'right primary Show source images > Show source groups';

// ---- What the card shows. On the right, the first in the markup is the rightmost.
drawn('a ready server with all rights: four buttons and three menus', all, {},
  left + ' | ' + show + ', Show source snapins, Show source printers | right secondary Pull firmware cache > Apply host Snapin assignments');
drawn('no edit right: Test is a plain button', ['delete', 'pick-snapin'], {canPullFirmware: false},
  'left danger Delete server | left secondary Test | ' + show + ', Show source snapins');
drawn('no right to pull a snapin: Show source snapins is not in the menu', ['edit', 'delete', 'apply-host-snapins'], {},
  left + ' | ' + show + ' | right secondary Pull firmware cache > Apply host Snapin assignments');
drawn('no right to map a printer: Show source printers is not in the menu', ['edit', 'delete', 'pick-snapin'], {canPullFirmware: false},
  left + ' | ' + show + ', Show source snapins');
drawn('no Pull firmware cache: Apply host Snapin assignments is a plain button', all, {canPullFirmware: false},
  left + ' | ' + show + ', Show source snapins, Show source printers | right secondary Apply host Snapin assignments');
drawn('no Apply host Snapin assignments: Pull firmware cache is a plain button', ['edit', 'delete', 'pick-snapin'], {},
  left + ' | ' + show + ', Show source snapins | right secondary Pull firmware cache');
drawn('no delete right: Edit is the first on the left', ['edit'], {canPullFirmware: false},
  'left secondary Edit > Replace token, Test | ' + show);
// Replace token is only for a server that has a token (#4405).
for (const [state, text] of [['n', 'Confirm pin'], ['c', 'Confirm new pin'], ['t', 'Save token and test']]) {
  drawn(text + ' is the only button on the right', all, {state},
    'left danger Delete server | left secondary Edit > Test | right primary ' + text);
  drawn(text + ': no button on the right without the edit right', ['delete'], {state, canPullFirmware: false},
    'left danger Delete server | left secondary Test');
}

// The label follows the four lists, so it keeps the space for each of them.
const site = open(['apply-export'], {}).$('label[for="remoteserver-apply-site-7"]');
check('the label of the destination site has space above it, below every list', site.hasClass('mt-3')
  && site.prevAll('.remoteserver-images, .remoteserver-groups, .remoteserver-snapins, .remoteserver-printers').length === 4);

// ---- The markup that Bootstrap and the click handlers need.
const page = open(all, {}), $ = page.$;
const arrows = $('.card-footer .dropdown-toggle-split');
check('each arrow opens a menu and has a name', arrows.length === 3 && arrows.get().every(a =>
  $(a).attr('data-bs-toggle') === 'dropdown' && $(a).attr('data-bs-reference') === 'parent'
  && $(a).find('.visually-hidden').text() === 'Toggle Dropdown'));
check('the handler class is the last class', $('.card-footer button').not(arrows).get().every(b =>
  /^remoteserver-/.test(b.className.split(' ').pop())));

// ---- Each action runs, from the button or from the menu.
const last = calls => calls[calls.length - 1] || {url: ''};
for (const [handler, sub] of [['show-images', 'getRemoteImages'], ['show-groups', 'getRemoteGroups'],
  ['show-snapins', 'getRemoteSnapins'], ['show-printers', 'getRemotePrinters']]) {
  page.btn(handler).trigger('click');
  check(handler + ' asks the source', last(page.gets).url.includes('sub=' + sub + '&id=7'), last(page.gets).url);
}
for (const [kind, sub, answer] of [['images', 'getRemoteImages', {data: []}], ['groups', 'getRemoteGroups', {data: [], sites: []}],
  ['snapins', 'getRemoteSnapins', {data: [], next: null, picks: [], groups: []}],
  ['printers', 'getRemotePrinters', {data: [], next: null, local: []}]]) {
  const name = texts['show-' + kind], text = () => page.btn('show-' + kind).text();
  page.gets.find(g => g.url.includes('sub=' + sub)).success(answer);
  check(name + ' shows its list', $('.remoteserver-' + kind + ' table[id]').length === 1);
  check(name + ' changes to Hide while its list is open', text() === texts['hide-' + kind], text());
  const asked = page.gets.length;
  page.btn('show-' + kind).trigger('click');
  check(name + ' comes back, the list closes and nothing is asked', text() === name && page.gets.length === asked
    && !$('.remoteserver-' + kind).children().length, text());
}
for (const [handler, sub] of [['pull-firmware', 'pullfirmware'], ['delete', 'deleteserver']]) {
  page.btn(handler).trigger('click');
  check(handler + ' posts', last(page.posts).url.endsWith('sub=' + sub) && last(page.posts).data.id === 7);
}
page.btn('edit').trigger('click');
check('Edit opens its dialog', page.modals.length === 1 && page.modals[0][0].is('#remoteserver-edit-modal'));
page.btn('host-snapins').trigger('click');
check('Apply host Snapin assignments opens its dialog', page.modals.length === 2
  && page.modals[1][0].find('.modal-title').text() === 'Apply host Snapin assignments');

// ---- Test in the menu of Edit: the menu closes and the arrow is off while it runs.
const test = page.btn('test-run'), arrow = test.closest('.btn-group').children('.dropdown-toggle-split');
const isOpen = () => test.closest('.dropdown-menu').hasClass('show');
const off = () => [test, arrow].map(b => !!b.prop('disabled')).join();
for (const [answer, reply] of [
  ['an answer', g => g.success({data: [{side: 'here', level: 'ok', message: 'It works'}]})],
  ['an error', g => g.error({responseJSON: {}})]
]) {
  arrow[0]?.click();
  check('Test, ' + answer + ': the arrow opens the menu', isOpen());
  test[0].click();
  check('Test, ' + answer + ': while it runs the menu is closed', !isOpen());
  check('Test, ' + answer + ': while it runs Test and the arrow are off', off() === 'true,true', off());
  check('Test, ' + answer + ': the other arrows stay on', arrows.not(arrow).filter(':enabled').length === 2);
  const asked = last(page.gets);
  check('Test, ' + answer + ': asks for a test of this server', asked.url.includes('sub=testServer&id=7'), asked.url);
  reply(asked);
  check('Test, ' + answer + ': both are on again', off() === 'false,false', off());
}
check('the result of Test shows in the card', $('.remoteserver-test').text().includes('It works'));
arrow[0]?.click();
check('the menu opens again after an error', isOpen());

const plain = open([], {canPullFirmware: false});
plain.btn('test-run').trigger('click');
check('Test as a plain button turns off only itself', plain.btn('test-run').prop('disabled')
  && !plain.$('.card-footer .dropdown-toggle-split:disabled').length);
last(plain.gets).success({data: []});
check('Test as a plain button is on again after the answer', !plain.btn('test-run').prop('disabled'));

if (failures) {
  console.log(failures + ' check(s) failed');
  process.exit(1);
}
console.log('all checks passed');
process.exit(0);
NODEEOF
