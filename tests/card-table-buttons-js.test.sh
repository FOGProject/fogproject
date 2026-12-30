#!/bin/bash
#
# The buttons below a table in a card or a tab, in the browser's half (#4041):
# which ones are off, for the ticked rows, when an action is in a menu.
#
#   - With no row ticked, every action that needs one is off, and so is the
#     arrow of a menu whose actions are all off.
#   - Approve all matching needs no ticked row: it and its arrow follow the
#     number of rows in the list.
#   - After a request, the MAC buttons follow the ticked rows.
#
# This EXECUTES the page scripts and the whole of fog.common.js on a real DOM
# (jsdom) with the real jQuery. Only the wire ($.apiCall), the DataTable and
# the widgets of the other tabs are stubbed. The markup is the one that
# FOGPage::makeActionGroup() draws; card-table-buttons.test.php pins it.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node or jsdom missing the test FAILS if CI is set, and
# prints SKIP otherwise.
#
# Usage: sh tests/card-table-buttons-js.test.sh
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
const source = {};
const read = f => source[f] || (source[f] = fs.readFileSync(js + f, 'utf8'));

let failures = 0;
function check(name, cond, got) {
  if (cond) {
    console.log('ok  ' + name);
  } else {
    console.log('FAIL: ' + name + (got === undefined ? '' : ' (got ' + got + ')'));
    failures++;
  }
}

// makeButton(), makeActionGroup() and actionBox(). The arrow of a group has
// the ID of its button and "-arrow", which only this test uses.
const button = id => '<button id="' + id + '" type="button" method="post" action="post-here"></button>';
const group = (id, menu) => '<div class="btn-group">' + button(id)
  + '<button type="button" id="' + id + '-arrow" class="dropdown-toggle-split"></button>'
  + '<ul class="dropdown-menu">' + menu.map(m => '<li><button type="button" class="dropdown-item" id="'
    + m + '" method="post" action="post-here"></button></li>').join('') + '</ul></div>';
const grid = (id, buttons) => '<div><table id="' + id + '"></table></div>'
  + '<div class="btn-actionbox" data-select-hint="rows first">' + buttons + '</div>';

// One page: its markup, then its script.
function open(query, script, body) {
  const dom = new jsdom.JSDOM('<!doctype html><body>' + body + '</body>', {
    runScripts: 'outside-only',
    url: 'http://localhost/fog/management/index.php?' + query
  });
  const w = dom.window;
  w.eval(read('jquery.min.js'));
  w.Pace = {track: fn => fn(), ignore: fn => fn()};
  w.eval(read('fog/fog.common.js'));
  const $ = w.$;
  const page = {w, $, tables: {}, posts: []};
  $.apiCall = (method, action, opts, cb) => { page.posts.push({method, action, opts, cb}); };
  $.fn.modal = function(act) {
    if (act === 'show' || act === 'hide') {
      this.trigger(act + '.bs.modal').trigger((act === 'show' ? 'shown' : 'hidden') + '.bs.modal');
    }
    return this;
  };
  $.hideModal = m => { m.modal('hide'); };
  $.notifyFromAPI = $.notify = () => {};
  // The other tabs of an edit page.
  $.registerAssociationTab = $.registerGeneralTab = () => {};
  $.fn.dataTable = {render: {text: () => String}};
  w.Common.iCheck = () => {};
  ['select2', 'inputmask', 'slider', 'datetimepicker', 'cron', 'tooltip'].forEach(name => {
    $.fn[name] = function() { return this; };
  });
  // The DataTable: its events, its rows and the ticked ones. As registerTable()
  // does, it hands the page's onSelect to fogWatchActionBox().
  $.fn.registerTable = function(onSelect, opts) {
    const node = this, events = $('<i>');
    const named = names => names.split(' ').map(n => n.indexOf('.') < 0 ? n + '.dt' : n).join(' ');
    const t = {
      ticked: [],
      shown: 3,
      table: () => ({container: () => node.parent()[0]}),
      rows: () => ({
        ids: () => ({toArray: () => t.ticked.slice()}),
        data: () => $.map(t.ticked, id => ({id: id})),
        count: () => t.ticked.length,
        deselect: () => { t.tick([]); }
      }),
      on: (names, fn) => { events.on(named(names), fn); return t; },
      draw: () => { events.trigger('draw.dt'); return t; },
      search: () => t,
      page: {info: () => ({recordsDisplay: t.shown})},
      ajax: {params: () => ({}), reload: () => { t.draw(); }},
      tick: ids => {
        const had = t.ticked.length;
        t.ticked = ids;
        if (had || ids.length) {
          events.trigger(ids.length ? 'select.dt' : 'deselect.dt');
        }
      }
    };
    if (typeof onSelect === 'function') {
      t.on('select deselect', () => { onSelect(t.rows()); });
    }
    page.tables[this.attr('id')] = t;
    w.fogWatchActionBox(t, onSelect);
    return t;
  };
  w.eval(read('fog/' + script));
  // The buttons that are on, by ID.
  page.on = ids => ids.filter(id => {
    if (!$('#' + id).length) {
      throw new Error('no #' + id);
    }
    return !$('#' + id).prop('disabled');
  }).join();
  return page;
}
// fogWatchActionBox() works one macrotask after the event.
const settle = () => new Promise(done => setTimeout(done, 20));

async function main() {
  // ---- Enable and Disable: the API Tokens page, and the user's two cards.
  const tokens = open('node=apitokens&sub=list', 'apitokens/fog.apitokens.list.js',
    grid('dataTable', button('deleteSelected') + group('apitokenEnable', ['apitokenDisable']) + button('issuetoken')));
  const user = open('node=user&sub=edit&id=7', 'user/fog.user.edit.js',
    grid('user-apitoken-table', button('apitoken-delete-selected')
      + group('apitoken-enable-selected', ['apitoken-disable-selected']) + button('issuetoken'))
    + grid('user-oauthclient-table', button('oauthclient-delete-selected') + button('oauthclient-rotate-selected')
      + group('oauthclient-enable-selected', ['oauthclient-disable-selected']) + button('oauthclient-create')));
  await settle();
  for (const [name, page, table, del, enable, disable, create, rotate] of [
    ['API Tokens', tokens, 'dataTable', 'deleteSelected', 'apitokenEnable', 'apitokenDisable', 'issuetoken'],
    ['user, Bearer tokens', user, 'user-apitoken-table', 'apitoken-delete-selected', 'apitoken-enable-selected',
      'apitoken-disable-selected', 'issuetoken'],
    ['user, OAuth clients', user, 'user-oauthclient-table', 'oauthclient-delete-selected', 'oauthclient-enable-selected',
      'oauthclient-disable-selected', 'oauthclient-create', 'oauthclient-rotate-selected']
  ]) {
    const t = page.tables[table], arrow = enable + '-arrow';
    const left = [del, enable, arrow, disable].concat(rotate || []);
    check(name + ': with no row ticked only the button on the right is on',
      page.on(left.concat(create)) === create, page.on(left.concat(create)));
    check(name + ': a button that is off says what to select',
      left.every(id => page.$('#' + id).attr('title') === 'rows first'));
    t.tick(['1']);
    await settle();
    check(name + ': with a row ticked all are on', page.on(left) === left.join(), page.on(left));
    if (rotate) {
      t.tick(['1', '2']);
      await settle();
      check(name + ': with two rows ticked only Rotate secret is off',
        page.on(left) === [del, enable, arrow, disable].join(), page.on(left));
      t.tick(['1']);
      await settle();
    }

    // Disable, from the menu, then a refusal.
    page.$('#' + disable).trigger('click');
    const post = page.posts.pop();
    check(name + ': Disable in the menu posts the ticked row',
      post && post.opts.enabled === 0 && post.opts.remitems.join() === '1');
    check(name + ': while the request runs all are off, the arrow too', page.on(left) === '', page.on(left));
    post.cb(true);
    await settle();
    check(name + ': after a refusal they are on for the ticked row', page.on(left) === left.join(), page.on(left));

    // The same refusal when a search took the ticked row away meanwhile.
    page.$('#' + enable).trigger('click');
    t.ticked = [];
    page.posts.pop().cb(true);
    check(name + ': after a refusal with no row ticked they stay off', page.on(left) === '', page.on(left));
    await settle();
    check(name + ': and they are off after the redraw', page.on(left) === '', page.on(left));
  }

  // ---- Pending MACs: Approve all matching needs no ticked row.
  const pending = open('node=host&sub=pendingMacs', 'host/fog.host.pendingMacs.js',
    '<form id="mac-pending-form" method="post" action="post-here">'
    + grid('dataTable', button('delete') + group('approve', ['approveAll'])) + '</form>'
    + '<div class="modal" id="approveModal"><div class="modal-body"></div>'
    + '<button id="confirmApproveModal" type="button"></button></div>');
  const macs = pending.tables.dataTable, row = ['delete', 'approve', 'approve-arrow', 'approveAll'];
  await settle();
  check('pending MACs: all are off before the rows are here', pending.on(row) === '', pending.on(row));
  macs.draw();
  await settle();
  check('pending MACs: with rows and none ticked, Approve all matching and its arrow are on',
    pending.on(row) === 'approve-arrow,approveAll', pending.on(row));
  macs.tick(['1']);
  await settle();
  check('pending MACs: with a row ticked all are on', pending.on(row) === row.join(), pending.on(row));
  macs.tick([]);
  await settle();
  pending.$('#approveAll').trigger('click');
  check('pending MACs: Approve all matching asks with the number of rows',
    /Approve all 3 pending MACs/.test(pending.$('#approveModal .modal-body').text()));
  pending.$('#confirmApproveModal').trigger('click');
  const all = pending.posts.pop();
  check('pending MACs: the confirm posts approveall', all && all.opts.approveall === 1 && all.opts.length === -1);
  check('pending MACs: while it runs the arrow is off too', pending.on(row) === '', pending.on(row));
  macs.shown = 0;
  all.cb(false);
  await settle();
  check('pending MACs: with no row left all are off', pending.on(row) === '', pending.on(row));

  // ---- Firmware: Exclude is the menu of Approve.
  const firmware = open('node=firmware&sub=list', 'firmware/fog.firmware.list.js',
    '<form id="firmware-form" method="post">' + grid('dataTable', button('firmware-clear')
      + group('firmware-approve', ['firmware-exclude']) + button('firmware-fetch-approved'))
    + '</form><div><table id="firmware-hosts"></table></div>');
  const fw = ['firmware-clear', 'firmware-approve', 'firmware-approve-arrow', 'firmware-exclude'];
  await settle();
  check('firmware: with no row ticked all are off', firmware.on(fw) === '', firmware.on(fw));
  firmware.tables.dataTable.tick(['k']);
  await settle();
  check('firmware: with a row ticked all are on', firmware.on(fw) === fw.join(), firmware.on(fw));
  firmware.$('#firmware-exclude').trigger('click');
  const excluded = firmware.posts.pop();
  check('firmware: Exclude in the menu posts the ticked row',
    /sub=exclude$/.test(excluded.action) && excluded.opts.groups.join() === 'k');
  check('firmware: while it runs its arrow is off', firmware.on(['firmware-approve-arrow', 'firmware-exclude']) === '');

  // ---- The MAC address tab of a host.
  const mac = ['image', 'unimage', 'client', 'unclient', 'pending', 'unpending'].map(n => 'macaddress-table-update-' + n);
  const host = open('node=host&sub=edit&id=7', 'host/fog.host.edit.js',
    grid('host-macaddresses-table', button('macaddress-table-delete') + group(mac[0], mac.slice(1)) + button('macaddress-add'))
    + '<table><tr><td id="cells"><input type="checkbox" class="imageIgnore" value="1">'
    + '<input type="checkbox" class="primary" belongsto="primaryMacs" value="2"></td></tr></table>');
  const hostMacs = host.tables['host-macaddresses-table'];
  const macRow = ['macaddress-table-delete', mac[0], mac[0] + '-arrow'].concat(mac.slice(1));
  await settle();
  check('MAC table: with no row ticked every action is off, and Add New MAC Address is on',
    host.on(macRow.concat('macaddress-add')) === 'macaddress-add', host.on(macRow.concat('macaddress-add')));
  hostMacs.tick(['1']);
  await settle();
  check('MAC table: with a row ticked all are on', host.on(macRow) === macRow.join(), host.on(macRow));
  // Each action of the menu posts, and the answer clears the ticks.
  for (const [id, flag] of [[mac[0], 'markimageignore'], [mac[1], 'markimageunignore'], [mac[2], 'markclientignore'],
    [mac[3], 'markclientunignore'], [mac[4], 'markpending'], [mac[5], 'markunpending'],
    ['macaddress-table-delete', 'removeMacs']]) {
    hostMacs.tick(['1']);
    host.$('#' + id).trigger('click');
    const post = host.posts.pop();
    check('MAC table: ' + id + ' posts ' + flag,
      post && post.opts[flag] === 1 && post.method === 'post' && post.action === 'post-here');
    post.cb(true);
    check('MAC table: ' + id + ', refused: on for the ticked row', host.on(macRow) === macRow.join(), host.on(macRow));
    post.cb(false);
    await settle();
    check('MAC table: ' + id + ', done: off with no row ticked', host.on(macRow) === '', host.on(macRow));
  }
  // A change to a box saves at once. The table is not the one that the browser
  // draws, so its cells are put where the script binds them, on a draw.
  host.$('#host-macaddresses-table').append(host.$('#cells').parent());
  hostMacs.draw();
  await settle();
  for (const [box, flag] of [['imageIgnore', 'updatechecks'], ['primary', 'updateprimary']]) {
    for (const refused of [true, false]) {
      host.posts.length = 0;
      host.$('#host-macaddresses-table input.' + box).trigger('change');
      const post = host.posts[0];
      check('MAC table: a change to ' + box + ' posts ' + flag, post && post.opts[flag] === 1);
      post.cb(refused);
      check('MAC table: after it, ' + (refused ? 'refused' : 'saved') + ', the buttons are off with no row ticked',
        host.on(macRow) === '', host.on(macRow));
      await settle();
      check('MAC table: and they stay off', host.on(macRow) === '', host.on(macRow));
    }
  }
}

main().then(() => {
  if (failures) {
    console.log(failures + ' check(s) failed');
    process.exit(1);
  }
  console.log('all checks passed');
  process.exit(0);
}, e => {
  console.log('FAIL: ' + (e && e.stack || e));
  process.exit(1);
});
NODEEOF
