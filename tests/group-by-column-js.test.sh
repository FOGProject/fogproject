#!/bin/bash
#
# A person groups a list by a column (#4303).
#
# This runs the real fog.common.js, jQuery, DataTables, RowGroup and Bootstrap
# in jsdom (tests/lib/fog-page.js), on a list with its rows in the browser and
# on a serverSide list. Only the server is a stand-in: it sorts and pages as
# FOGManagerController does, and it keeps the preferences. A choice loads the
# page again, so the test opens a second page with the JSON of the shell, and
# checks that:
#  - the header menu, its keys and the "Group by" button offer the columns that
#    sort, and nothing else opens the menu;
#  - a list that a person cannot sort freely has no menu and no button;
#  - a grouped list has pages, whole groups, one heading for each value and for
#    each day, and a heading that shows what the cell shows;
#  - a sort, a moved column, a hidden column and a turned group keep it whole;
#  - a failed save and unsaved changes do not load the page again;
#  - the same tab is open after it.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node or jsdom missing the test FAILS if CI is set, and
# prints SKIP otherwise.
#
# Usage: bash tests/group-by-column-js.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u
cd "$(dirname "$0")/.." || exit 1
if ! command -v node >/dev/null 2>&1; then
    [ -n "${CI:-}" ] && { echo "FAIL: node is not installed"; exit 1; }
    echo "SKIP: node is not installed"
    exit 0
fi

node <<'NODEEOF'
const fs = require('fs');
const fog = require('./tests/lib/fog-page.js');
const { check, finish } = fog;
const js = './packages/web/management/js/';
const read = (file) => fs.readFileSync(js + file, 'utf8');
const pause = (ms) => new Promise((done) => setTimeout(done, ms));
// Waits a moment, and then until the newest page has every answer and has
// drawn every table. A busy machine needs longer than any fixed time. A page
// that is never ready goes on after 10 seconds, and its checks fail.
let newest = null;
const wait = async (ms) => {
  await pause(ms || 40);
  for (let quiet = 0, i = 0; quiet < 3 && i < 1000; i++) {
    const ready = !newest || (newest.waiting === 0
      && newest.$.fn.dataTable.tables().every((node) => newest.$(node).DataTable().settings()[0]._bInitComplete));
    quiet = ready ? quiet + 1 : 0;
    await pause(10);
  }
};
const copy = (value) => JSON.parse(JSON.stringify(value));

// The raw time is the time of the server, and <key>__display is the time of
// the person: rows 2 and 3 are 2 January there and 3 January here.
const day = (raw, shown) => ({when: raw, when__display: shown});
const rows = [
  {id: 1, name: 'pc4', owner: 'Admin', ...day('2026-01-02 08:00:00', '02.01.2026 09:00')},
  {id: 2, name: 'pc2', owner: 'zoé', ...day('2026-01-02 23:10:00', '03.01.2026 00:10')},
  {id: 3, name: 'pc6', owner: 'admin', ...day('2026-01-02 23:50:00', '03.01.2026 00:50')},
  {id: 4, name: 'pc1', owner: '<b>x</b>', ...day('2026-01-03 09:00:00', '03.01.2026 10:00')},
  {id: 5, name: 'pc3', owner: 'Ádmin', ...day('', '')},
  {id: 6, name: 'pc5', owner: null, when: null},
  {id: 7, name: 'pc7', owner: '', ...day('2026-01-01 09:00:00', '01.01.2026 10:00')},
  {id: 8, name: 'pc8', owner: 'Zoe', ...day('2026-01-01 08:00:00', '01.01.2026 09:00')}
].map((row) => ({key: 'SECRET' + row.id % 2, sum: 9 - row.id, ...row}));
// The collation of the database: no case, no accents.
const fold = (value) => (value === null ? '' : String(value)).normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

const columns = ($) => [
  {data: 'name', render: $.fn.dataTable.render.text()},
  {data: 'owner', render: $.fn.dataTable.render.text()},
  {data: 'when'},
  {data: 'key', render: (d, t) => (t === 'display' ? '***' + d.slice(-1) : d)},
  {data: 'sum'},
  {data: 'id', orderable: false}
];
const titles = ['Name', 'Owner', 'When', 'Key', 'Sum', 'Id'];
const head = '<thead><tr>' + titles.map((title) => '<th>' + title + '</th>').join('') + '</tr></thead>';
const grid = (id) => '<table id="' + id + '">' + head + '</table>';

// What complex() answers: only a column that the request marks as orderable
// sorts, and the ID ends the order.
function list(page, data) {
  const at = (key) => data.get(key);
  const order = [];
  for (let i = 0; at('order[' + i + '][column]') !== null; i++) {
    const column = 'columns[' + at('order[' + i + '][column]') + ']';
    if (at(column + '[orderable]') === 'true') {
      order.push([at(column + '[data]'), at('order[' + i + '][dir]')]);
    }
  }
  page.sent.push(order);
  const sorted = copy(rows).sort((a, b) => {
    for (const [key, dir] of order) {
      const [x, y] = [fold(a[key]), fold(b[key])];
      if (x !== y) {
        return (x < y ? -1 : 1) * (dir === 'desc' ? -1 : 1);
      }
    }
    return a.id - b.id;
  });
  const start = Number(at('start'));
  const length = Number(at('length'));
  return {
    draw: Number(at('draw')), recordsTotal: rows.length, recordsFiltered: rows.length,
    data: length < 0 ? sorted : sorted.slice(start, start + length),
    _searchtypes: {name: 'string', owner: 'string', when: 'date'},
    _groupable: {name: true, owner: true, when: true, key: true, sum: false, id: true}
  };
}

// One page. `server` is what stays when the page loads again: the preferences.
async function open(server, options = {}) {
  const groups = Object.fromEntries(Object.entries(server.prefs).filter(([key]) => /^dt\..*\.group$/.test(key)));
  const win = fog.open('<input type="hidden" id="pageLength" value="' + (options.length || 5) + '">'
    + '<input type="hidden" id="scrollMode" value="infinite">'
    + '<script type="application/json" id="fog-table-groups">' + JSON.stringify(groups) + '</script>'
    + '<div id="ajaxPageWrapper">' + (options.html || grid('dataTable')) + '</div>', {
    address: options.address || '?node=host', tables: true
  });
  ['bootstrap5.bundle.min.js', 'moment.min.js', 'dataTables.dateTime.min.js'].forEach((file) => win.eval(read(file)));
  win.document.documentElement.setAttribute('data-fog-date-format', 'DD.MM.YYYY');
  const $ = win.$;
  const page = {win, $, sent: [], waiting: 0, reloads: 0, toasts: [], asked: [], errors: []};
  win.addEventListener('error', (e) => page.errors.push(e.message));
  $.fx.off = true;
  $.fn.dataTable.ext.errMode = 'throw';
  $.reloadKeepingToasts = () => { page.reloads++; };
  $.notifyFromAPI = (answer, xhr) => { page.toasts.push([xhr.status, answer && answer.error]); };
  win.bootbox = {confirm: (text, answer) => page.asked.push({text, answer})};
  $.ajaxTransport('+*', (request) => ({
    send: (headers, complete) => {
      page.waiting++;
      const answer = (status, body) => setTimeout(() => {
        page.waiting--;
        complete(status, 'x', {text: JSON.stringify(body)}, 'Content-Type: application/json');
      }, 1);
      const pref = /userpref\/(.*)$/.exec(request.url);
      if (!pref) {
        answer(200, list(page, new win.URLSearchParams(request.data)));
        return;
      }
      const key = decodeURIComponent(pref[1]);
      if (request.type === 'GET') {
        answer(200, {value: server.prefs[key] || ''});
        return;
      }
      if (server.fails && /\.group$/.test(key)) {
        answer(500, {error: 'no'});
        return;
      }
      if (request.type === 'DELETE') {
        delete server.prefs[key];
      } else {
        server.prefs[key] = JSON.parse(request.data).value;
      }
      answer(200, {});
    },
    abort: () => {}
  }));

  page.api = (id = 'dataTable') => $('#' + id).DataTable();
  page.start = (id = 'dataTable', extra = {}) => $('#' + id).registerTable(null, {
    order: [[0, 'asc']], columns: columns($), data: copy(rows), rowId: 'id', ...extra
  });
  page.box = (id) => $(page.api(id).table().container());
  // The rows on the screen: a heading as "# text", and a row as its name.
  page.shows = (id = 'dataTable') => $('#' + id + ' tbody tr').toArray().map((tr) => ($(tr).hasClass('dtrg-group')
    ? '# ' + $(tr).text() : page.api(id).row(tr).data().name));
  page.headings = (id) => page.shows(id).filter((text) => /^#/.test(text)).map((text) => text.slice(2));
  page.header = (title, id) => page.box(id).find('thead th[data-dt-column]').filter(function() {
    return $(this).find('.dt-column-title').text() === title;
  })[0];
  page.menu = () => $('.fog-group-menu button').toArray().map((button) => (button.getAttribute('aria-checked') === 'true'
    ? '*' : '') + $(button).text());
  page.fire = (el, type, init) => {
    const event = new win[/^key/.test(type) ? 'KeyboardEvent' : 'MouseEvent'](type, {bubbles: true, cancelable: true, ...init});
    el.dispatchEvent(event);
    return event.defaultPrevented;
  };
  page.pick = async (text) => {
    $('.fog-group-menu button').filter(function() { return $(this).text() === text; })[0].click();
    await wait();
  };
  page.button = (id) => page.box(id).find('.dt-buttons button').filter(function() {
    return $(this).text().trim() === 'Group by';
  });
  page.scrolls = () => !!page.api().settings()[0].oScroller;
  newest = page;
  return page;
}
const fromServer = {data: undefined, serverSide: true, processing: true, ajax: {url: 'index.php?node=host&sub=list', type: 'POST'}};
const LAYOUT = 'dt.host.list.dataTable';
const GROUP = LAYOUT + '.group';

(async () => {
  // ------------------------------------------------ nobody grouped the list
  let server = {prefs: {}};
  let p = await open(server);
  p.start();
  await wait();
  check('no list has a group for a person who never chose one', [[], true], [p.headings(), p.scrolls()]);
  check('the toolbar has one button', 1, p.button().length);
  p.button()[0].click();
  check('with each column that sorts, and None is chosen', ['Name', 'Owner', 'When', 'Key', 'Sum', '*None'], p.menu());

  // --------------------------------------------------------------- the menu
  p = await open(server);
  p.start('dataTable', fromServer);
  await wait();
  p.button()[0].click();
  check('a column that the server does not sort is not offered', ['Name', 'Owner', 'When', 'Key', '*None'], p.menu());
  check('a right click on a header opens the menu', true, p.fire(p.header('Owner'), 'contextmenu', {clientX: 3, clientY: 4, button: 2}));
  check('with one choice, in place of the open menu', [['Group by Owner'], 1], [p.menu(), p.$('.fog-group-menu').length]);
  p.fire(p.win.document.activeElement, 'keydown', {key: 'Escape'});
  check('Escape closes it, and the header has the focus', [0, true],
    [p.$('.fog-group-menu').length, p.win.document.activeElement === p.header('Owner')]);
  for (const [name, key] of [['Shift+F10', {key: 'F10', shiftKey: true}], ['the menu key', {key: 'ContextMenu'}]]) {
    p.fire(p.header('Owner'), 'keydown', key);
    check(name + ' opens it', ['Group by Owner'], p.menu());
    p.fire(p.win.document.body, 'mousedown');
    check('and a click elsewhere closes it', [], p.menu());
  }
  p.fire(p.header('Owner'), 'keydown', {key: 'F10'});
  check('F10 alone does not', [], p.menu());
  check('a header that cannot be grouped keeps the menu of the browser', [false, false],
    [p.fire(p.header('Sum'), 'contextmenu'), p.fire(p.header('Id'), 'contextmenu')]);
  const search = p.box().find('tr.fog-colsearch-row').find('input, select').first();
  check('and so does the column search row', [1, false, []], [search.length, p.fire(search[0], 'contextmenu'), p.menu()]);
  const strip = p.box().find('.fog-col-resizer')[0];
  check('the resize strip starts a drag with the left button only', [false, true],
    [3, 1].map((which) => p.fire(strip, 'mousedown', {which})));
  p.fire(p.win.document, 'mouseup');

  // ----------------------------------------------------- the choice is saved
  p.fire(p.header('Owner'), 'contextmenu');
  await p.pick('Group by Owner');
  check('the choice is saved under the list, and the page loads again', ['owner', 1], [server.prefs[GROUP], p.reloads]);

  // ------------------------------------- the second page, and its two kinds
  for (const [kind, extra] of [['browser', {}], ['server', fromServer]]) {
    const name = kind + ': ';
    const whole = () => {
      const seen = p.headings().map(fold);
      return seen.length === new Set(seen).size && seen.length;
    };
    server = {prefs: {[GROUP]: 'owner'}};
    p = await open(server, {address: '?node=host&sub=list'});
    p.start('dataTable', extra);
    await wait();
    check(name + 'the list has pages of the default length', [true, 5, false],
      [p.box().find('.dt-paging .page-link').length > 0, p.api().page.len(), p.scrolls()]);
    const all = [p.shows()];
    p.api().page(1).draw(false);
    await wait();
    all.push(p.shows());
    // The browser reads the text of <b>x</b> to sort it, as DataTables does.
    check(name + 'case and accents make no other group, Null and "" are (empty), and a page repeats the heading',
      kind === 'browser'
        ? [['# (empty)', 'pc5', 'pc7', '# Ádmin', 'pc3', 'pc4', 'pc6'], ['# <b>x</b>', 'pc1', '# zoé', 'pc2', 'pc8']]
        : [['# (empty)', 'pc5', 'pc7', '# <b>x</b>', 'pc1', '# Ádmin', 'pc3', 'pc4'], ['# admin', 'pc6', '# zoé', 'pc2', 'pc8']], all);
    check(name + 'markup in an escaped column is text in the heading', 0, p.$('#dataTable .dtrg-group b').length);

    p.api().page.len(-1).draw();
    await wait();
    check(name + 'four groups', 4, whole());
    p.header('Name').click();
    await wait();
    const first = p.shows()[1];
    p.header('Name').click();
    await wait();
    check(name + 'another sort keeps the groups whole, and sorts in them', [4, false],
      [whole(), p.headings()[0] === '(empty)' && first === p.shows()[1] && p.api().order()[0][1] === 'desc']);

    const up = p.headings().map(fold);
    p.header('Owner').click();
    await wait();
    check(name + 'a click on the grouped header turns the groups around', up.slice().reverse(), p.headings().map(fold));
    check(name + 'and it stays out of the order of the person', [], p.api().order().filter((entry) => entry[0] === 1));
    p.fire(p.header('Owner'), 'keydown', {key: 'Enter'});
    await wait();
    check(name + 'Enter turns them back, and the header keeps its tab stop', [up, '0'],
      [p.headings().map(fold), p.header('Owner').getAttribute('tabindex')]);
    p.fire(p.header('Owner'), 'keydown', {key: ' '});
    await wait();
    check(name + 'and so does Space', up.slice().reverse(), p.headings().map(fold));
    p.button()[0].click();
    check(name + 'the button shows the chosen column', '*Owner', p.menu()[1]);

    p.api().colReorder.move(1, 3);
    await wait();
    p.header('When').click();
    await wait();
    check(name + 'a moved column keeps the groups', [4, up.slice().reverse()], [whole(), p.headings().map(fold)]);
    p.api().column(3).visible(false);
    await wait();
    p.api().draw(false);
    await wait();
    check(name + 'and so does a hidden one', 4, whole());
    p.button()[0].click();
    check(name + 'which the menu still shows as chosen', '*Owner', p.menu()[3]);
    if (kind === 'server') {
      check(name + 'each request sorts by it first', true, p.sent.every((order) => order.length && order[0][0] === 'owner'));
    }
    const layout = JSON.parse(server.prefs[LAYOUT]);
    check(name + 'the direction is in the layout', ['desc', false],
      [layout.fogGroupDir, layout.fogOrder.some((entry) => entry[0] === 'owner')]);

    // The same list after a new sign-in, by its short address.
    server.prefs['dt.host..dataTable'] = server.prefs[LAYOUT];
    p = await open(server);
    p.start('dataTable', extra);
    await wait(80);
    check(name + 'the next visit has the group, its direction and the chosen length', [up.slice().reverse(), -1],
      [p.headings().map(fold), p.api().page.len()]);
    if (kind === 'server') {
      check(name + 'from its first request', ['owner', 'desc'], p.sent[0][0]);
    }

    // Another column starts ascending, and the layout stays.
    server.prefs[GROUP] = 'when';
    p = await open(server);
    p.start('dataTable', extra);
    await wait(80);
    check(name + 'one heading for each day of the person', ['(empty)', '01.01.2026', '02.01.2026', '03.01.2026'], p.headings());
    server.prefs[GROUP] = 'key';
    p = await open(server);
    p.start('dataTable', extra);
    await wait(80);
    check(name + 'a masked key is masked in the heading', ['***0', '***1'], p.headings());

    p.fire(p.header('Name'), 'contextmenu');
    check(name + 'a grouped list can lose its group', ['Group by Name', 'Remove grouping'], p.menu());
    await p.pick('Remove grouping');
    check(name + 'the choice is gone', [false, 1], [GROUP in server.prefs, p.reloads]);
    p = await open(server);
    p.start('dataTable', extra);
    await wait(80);
    check(name + 'and the list follows the server again', [[], true], [p.headings(), p.scrolls()]);
    check(name + 'no error on the page', [], p.errors);
  }

  // A layout from before the group sorted by the same column.
  p = await open({prefs: {[GROUP]: 'owner', [LAYOUT]: JSON.stringify({
    time: Date.now(), order: [[1, 'desc'], [0, 'desc']], fogOrder: [['owner', 'desc'], ['name', 'desc']]
  })}}, {address: '?node=host&sub=list'});
  p.start();
  await wait(80);
  check('an old sort by the grouped column leaves the order of the person', [[0, 'desc']], p.api().order());
  check('and a new group starts ascending', '(empty)', p.headings()[0]);

  // Cells with the HTML of the server: the same text is the same group.
  p = await open({prefs: {[GROUP]: 'owner'}});
  const cells = ['<a href="?id=1">Lab</a>', '<span class="text-muted">&mdash;</span>', '<a href="?id=2">lab</a>', null, ''];
  p.start('dataTable', {
    data: cells.map((owner, i) => ({...copy(rows[i]), owner})),
    columns: columns(p.$).map((column) => (column.data === 'owner' ? {data: 'owner'} : column))
  });
  await wait();
  check('two links with one text are one group, and a dash is (empty)', ['(empty)', 'Lab'], p.headings());
  // A rate sorts by its number only, and a flag is a live checkbox.
  const box = (id, on) => '<input type="checkbox" class="flag" name="flag" id="flag' + id + '" value="' + id + '"' + (on ? ' checked' : '') + '>';
  const own = async (owners, column) => {
    p = await open({prefs: {[GROUP]: 'owner'}});
    p.start('dataTable', {
      data: owners.map((owner, i) => ({...copy(rows[i]), owner})),
      columns: columns(p.$).map((old) => (old.data === 'owner' ? {data: 'owner', ...column} : old))
    });
    await wait();
  };
  await own(['120 (24 %)', '120 (30 %)', '90 (1 %)', '120 (24 %)', '120 (30 %)'], {type: 'num', render: (d, t) => (t === 'sort' ? parseInt(d, 10) : d)});
  check('a group is whole when its column sorts by a part of the text', ['90 (1 %)', '120 (24 %)', '120 (30 %)'], p.headings());
  p.api().row(1).remove().draw();
  check('a removed row leaves the groups whole', ['90 (1 %)', '120 (24 %)', '120 (30 %)'], p.headings());
  await own(['1', '0', '1'], {render: (d, t, row) => (t === 'display' ? box(row.id, d === '1') : d)});
  check('a checkbox in a heading is a picture of the one in the row', [2, [false, true], 3, 2],
    [p.$('.dtrg-group input:disabled').length, p.$('.dtrg-group input').toArray().map((el) => el.checked),
      p.$('#dataTable .flag, #dataTable [name], #dataTable input[id]').length, p.$('#dataTable .flag:checked').length]);
  p.fire(p.header('Name'), 'contextmenu');
  p.win.document.dispatchEvent(new p.win.Event('scroll'));
  check('a scroll of the page closes the menu', [], p.menu());

  // ---------------------------------------- a key that the list cannot group by
  for (const key of ['nothing', 'id']) {
    p = await open({prefs: {[GROUP]: key}});
    p.start();
    await wait();
    check('the key "' + key + '" gives no group', [[], true], [p.headings(), p.scrolls()]);
  }
  p = await open({prefs: {[GROUP]: 'sum'}});
  p.start('dataTable', fromServer);
  await wait();
  check('a group that the server does not sort has no headings', [], p.headings());

  // A report sends the text that it shows, with no second value for the person.
  const times = ['2026-01-02 08:00:00', '2026-01-02 23:10:00', '03.01.2026 09:00', '2026-01-02', 'at 10:00', '7 of 12:30', '', null];
  const texts = () => copy(rows).map(({when__display: gone, ...row}, i) => ({...row, when: times[i]}));
  p = await open({prefs: {[GROUP]: 'when'}}, {length: 50});
  p.start('dataTable', {data: texts()});
  await wait();
  check('a time that is only text groups by its day, and other text by itself',
    ['(empty)', '03.01.2026', '2026-01-02', '7 of 12:30', 'at 10:00'], p.headings());
  p = await open({prefs: {[GROUP]: 'when'}}, {length: 50});
  p.start('dataTable', {
    data: texts().slice(0, 2),
    columns: columns(p.$).map((column) => (column.data === 'when' ? {...column, render: (d, t) => (t === 'display' ? 'x' + d : d)} : column))
  });
  await wait();
  check('but not when the cell shows something else than the value', ['x2026-01-02 08:00:00', 'x2026-01-02 23:10:00'], p.headings());

  // ------------------------------------------------ lists without a "Group by"
  const none = {
    'does not sort': {ordering: false},
    'has paging: false': {paging: false, scroller: false},
    'has its own rowGroup': {rowGroup: {dataSrc: 'owner'}},
    'has its own orderFixed': {orderFixed: {pre: [[1, 'asc']]}},
    'sorts by no column': {columns: titles.map((title, i) => ({data: ['name', 'owner', 'when', 'key', 'sum', 'id'][i]})),
      columnDefs: [{targets: '_all', orderable: false}]}
  };
  for (const [why, extra] of Object.entries(none)) {
    p = await open({prefs: {[GROUP]: 'name'}});
    p.start('dataTable', extra);
    await wait();
    check('a list that ' + why + ' has no button and no menu', [0, false],
      [p.button().length, p.fire(p.header('Name'), 'contextmenu')]);
  }
  p = await open({prefs: {}}, {html: '<table id="dataTable">' + head + '<tbody><tr>' + '<td>1</td>'.repeat(6) + '</tr></tbody></table>'});
  p.$('#dataTable').registerTable(null, {order: []});
  await wait();
  check('a list with no key, which takes its rows from the page, has neither', [0, false],
    [p.button().length, p.fire(p.header('Name'), 'contextmenu')]);
  p = await open({prefs: {}}, {html: '<table class="noid">' + head + '</table>'});
  p.$('.noid').registerTable(null, {columns: columns(p.$), data: copy(rows)});
  // DataTables gives the table an ID of its own, after registerTable() looked.
  await wait();
  check('nor has a table with no ID', 0, p.$('.dt-buttons button').filter((i, b) => /Group by/.test(p.$(b).text())).length);
  p = await open({prefs: {}});
  p.start('dataTable', {columns: columns(p.$).map((column, i) => (i === 1 ? {...column, orderData: 0} : column))});
  await wait();
  p.button()[0].click();
  check('a column that sorts by another one is not offered', ['Name', 'When', 'Key', 'Sum', '*None'], p.menu());

  // -------------------- a list that the server printed: the names are its keys
  p = await open({prefs: {'dt.host..printed.group': 'c1'}}, {
    html: '<table id="printed" data-fog-list><thead><tr><th>Site</th><th>State</th></tr></thead><tbody>'
      + [['a', 'On'], ['b', 'Off'], ['c', 'on']].map((r) => '<tr><td>' + r[0] + '</td><td><b>' + r[1] + '</b></td></tr>').join('')
      + '</tbody></table>'
  });
  p.win.fogStartLists();
  await wait();
  check('a printed list groups by the text of its cells', ['Off', 'On'],
    p.$('#printed .dtrg-group').toArray().map((tr) => p.$(tr).text()));

  // ------------------------------------------- two lists, tabs, and a failure
  const pane = (id, active, inner) => '<div class="tab-pane' + (active ? ' active show' : '') + '" id="' + id + '">' + inner + '</div>';
  const tab = (id, active) => '<li><a class="nav-link' + (active ? ' active' : '') + '" data-bs-toggle="tab" href="#' + id + '">' + id + '</a></li>';
  const nav = (...tabs) => '<ul class="nav nav-tabs">' + tabs.join('') + '</ul>';
  const tabs = nav(tab('general', true), tab('outer')) + '<div class="tab-content">'
    + pane('general', true, '<form id="edit" action="x"><input id="field"></form><form>' + grid('one') + '</form>'
      + '<div class="modal" id="dialog"><form><input id="inner"></form></div>')
    + pane('outer', false, nav(tab('first', true), tab('second')) + '<div class="tab-content">'
      + pane('first', true, 'x') + pane('second', false, grid('two')) + '</div>') + '</div>';
  server = {prefs: {'dt.host.edit.one.group': 'owner'}};
  p = await open(server, {html: tabs, address: '?node=host&sub=edit&id=1', length: 50});
  p.start('one');
  p.start('two');
  await wait();
  p.button('two')[0].click();
  await p.pick('Key');
  check('a choice on a tab names the tab in the address', ['#second', 1], [p.win.location.hash, p.reloads]);
  p = await open(server, {html: tabs, address: '?node=host&sub=edit&id=1#second', length: 50});
  p.start('one');
  p.start('two');
  await wait(400);
  check('two lists on one page have their own groups', [4, ['***0', '***1']], [p.headings('one').length, p.headings('two')]);
  check('and the same tab is open, in its outer tab', [true, true, false],
    ['outer', 'second', 'general'].map((id) => p.$('#' + id).hasClass('active')));

  server.fails = true;
  p.button('two')[0].click();
  await p.pick('None');
  check('a failed save says so and does not load the page', [[[500, 'no']], 0, 'key'],
    [p.toasts, p.reloads, server.prefs['dt.host.edit.two.group']]);
  server.fails = false;

  // --------------------------------------------------------- unsaved changes
  const choose = async (text) => {
    p.button('two')[0].click();
    await p.pick(text);
  };
  const mine = () => server.prefs['dt.host.edit.two.group'];
  p.$('#field').val('x').trigger('change');
  await choose('Name');
  check('a change by a script is no unsaved change', [0, 1, 'name'], [p.asked.length, p.reloads, mine()]);
  p.fire(p.box('one').find('.dt-search input')[0], 'input');
  await choose('Owner');
  check('nor is a search in a list', [0, 2, 'owner'], [p.asked.length, p.reloads, mine()]);
  p.fire(p.$('#inner')[0], 'input');
  p.$('#dialog').trigger('hidden.bs.modal');
  await choose('Name');
  check('nor is a form in a dialog that closed', [0, 3, 'name'], [p.asked.length, p.reloads, mine()]);
  p.$('#field').val('mine');
  p.fire(p.$('#field')[0], 'input');
  await choose('Owner');
  check('unsaved changes ask first', ['This page has unsaved changes. Discard them?', 3, 'name'],
    [p.asked[0] && p.asked[0].text, p.reloads, mine()]);
  p.asked[0].answer(false);
  await wait();
  check('Cancel keeps them, and saves nothing', ['mine', 3, 'name'], [p.$('#field').val(), p.reloads, mine()]);
  await choose('Owner');
  p.asked[1].answer(true);
  await wait();
  check('OK discards them', [4, 'owner'], [p.reloads, mine()]);
  p.$.apiCall = (method, action, data, done) => done({status: 400}, {});
  p.$('#edit').processForm();
  await choose('Name');
  check('a form that did not save still asks', 3, p.asked.length);
  p.$.apiCall = (method, action, data, done) => done(null, {});
  p.$('#edit').processForm();
  await choose('Name');
  check('a saved form does not', [3, 5], [p.asked.length, p.reloads]);
  p.$('#field').trigger('select2:select');
  await choose('Owner');
  check('a choice in a Select2 box is a change too', 4, p.asked.length);
  finish();
})().catch((error) => {
  console.log('FAIL: ' + error.stack);
  process.exit(1);
});
NODEEOF
