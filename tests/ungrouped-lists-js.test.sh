#!/bin/bash
#
# The ten lists that had a built-in row group follow the setting
# FOG_TABLE_SCROLL_MODE, and each former heading is a visible column (#4302).
#
# This runs fog.report.file.js, fog.group.edit.js and the two scripts of the
# downloads in jsdom (tests/lib/fog-page.js) with the real fog.common.js and
# DataTables. Only the server, the other tables of the group page and
# Bootstrap's modal are stand-ins.
#
# jsdom has no layout, so the widths of the columns are not checked here.
#
# Usage: sh tests/ungrouped-lists-js.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u
cd "$(dirname "$0")/.." || exit 1
if ! command -v node >/dev/null 2>&1; then
    [ -n "${CI:-}" ] && { echo "FAIL: node is not installed"; exit 1; }
    echo "SKIP: node is not installed"
    exit 0
fi

node <<'NODEEOF'
const fs = require('node:fs');
const fog = require('./tests/lib/fog-page.js');
const { check, finish } = fog;
const scripts = 'packages/web/management/js/fog/';
const settle = () => new Promise((done) => setTimeout(done, 40));

const ROWS = 40;
const two = (n) => String(n).padStart(2, '0');
const KEY = 'BBBBB-CCCCC-DDDDD-FFFFF-GGGGG';
const MASK = 'BBBBB-•••••-•••••-•••••-GGGGG';
const link = (n) => '<a href="?node=host&sub=edit&id=' + n + '">pc' + two(n) + '</a>';
// The rows as the server sends them. A list reads the fields that it needs.
const rows = Array.from({ length: ROWS }, (none, i) => ({
  id: i + 1, hostLink: link(i + 1), mainlink: link(i + 1), hostname: 'pc' + two(i + 1), username: 'user' + two(i + 1),
  createdTime: '2026-12-01 10:00:' + two(i), completedTime: '', checkin: '2026-12-01 10:00:' + two(i), complete: '',
  path: '/images/' + i, pathtype: 'Image', taskstatename: 'Complete', createdBy: 'admin', summary: 'x', ip: '10.0.0.1',
  mac: '00:00:00:00:00:' + two(i), mac_vendor: '', primac: '00:00:00:00:00:' + two(i), productKey: KEY,
  action: 'Login', description: '', statename: 'Complete', taskTypeName: 'Deploy', imageName: 'lab', text: '',
  snapinLink: 'x', diff: '', return: '0', status: 'Complete',
}));
const files = ['one', 'two', 'three'].map((tag, i) => ({
  tag_name: tag, version: '6.12', arch: 'x86_64', type: 'FOS', date: 'December ' + (i + 1) + ', 2026', created: i + 1,
  download: '../management/index.php?node=kernels&file=' + tag + '&arch=x86_64',
}));

// Each list: the columns, the position of the former heading, and its text in
// the first row.
const report = (name, table, titles, column, text) => ({
  name, table, titles, column, text, script: 'report/fog.report.file.js',
  address: '?node=report&sub=file&f=' + Buffer.from(name).toString('base64'),
});
const group = (name, table, titles) => ({
  name, table, titles, column: 0, text: 'pc01', script: 'group/fog.group.edit.js', address: '?node=group&sub=edit&id=7',
});
const downloads = (role) => ({
  name: role, table: 'dataTable', titles: ['Tag Name', 'Version', 'Architecture', 'Type', 'Date'], column: 4,
  text: 'December 3, 2026', script: 'kernels/fog.kernels.' + role + '.js', address: '?node=kernels&sub=' + role,
});
const lists = [
  report('file deleter', 'filedeleterlist-table', ['Path', 'Type', 'State', 'Created', 'Completed', 'By'], 3, /2026/),
  report('history report', 'history-table', ['User', 'Time', 'Information', 'IP'], 1, /2026/),
  report('hosts and users', 'userlogin-table', ['User Name', 'Host Name', 'Date'], 1, 'pc01'),
  report('pending mac list', 'pendingmac-table', ['Host Name', 'MAC Address'], 0, 'pc01'),
  report('product keys', 'hostkeys-table', ['Host Name', 'Primary MAC', 'Product Key'], 2, MASK),
  group('login history', 'group-login-history-table', ['Host Name', 'Time', 'Action', 'Username', 'Description']),
  group('image history', 'group-image-history-table', ['Host Name', 'Engineer', 'Time', 'State', 'Task Type', 'Image', 'Message']),
  group('snapin history', 'group-snapin-history-table', ['Host Name', 'Snapin', 'Start', 'Complete', 'Duration', 'Code', 'Status']),
  downloads('kernel'),
  downloads('initrd'),
];

// The page of a list, with its script and this scroll mode.
const open = async (list, mode) => {
  const win = fog.open('<input type="hidden" id="pageLength" value="25"><input type="hidden" id="scrollMode" value="' + mode + '">'
    + '<select id="fos-update-channel"><option>release</option><option>latest</option></select><span id="fos-update-status"></span>'
    + '<table id="' + list.table + '"><thead><tr>' + list.titles.map((title) => '<th>' + title + '</th>').join('') + '</tr></thead></table>'
    + '<button id="download-send"></button><div id="downloadModal"><span id="download-fos-build"></span></div>',
  { address: list.address, tables: true });
  const $ = win.$;
  const page = { win, $, requests: [], dialogs: [], errors: [] };
  win.addEventListener('error', (e) => page.errors.push(e.message));
  $.fn.dataTable.ext.errMode = 'throw';
  win.Pace = { track: (fn) => fn(), ignore: (fn) => fn() };
  win.Common.iCheck = () => {};
  win.fogPrefStore = () => {};
  win.fogPrefFetch = (key, done) => done(null, '');
  ['select2', 'inputmask', 'slider', 'datetimepicker', 'cron', 'tooltip', 'setLoading'].forEach((name) => {
    $.fn[name] = function() { return this; };
  });
  $.fn.modal = function(what) { page.dialogs.push(this.attr('id') + ' ' + what); return this; };
  // The other tables of the group page are not on this page.
  const real = $.fn.registerTable;
  const none = {
    rows: () => ({ ids: () => ({ toArray: () => [] }), data: () => [], count: () => 0, deselect: () => {} }),
    table: () => ({ container: () => win.document.createElement('div'), node: () => win.document.createElement('table') }),
    page: { info: () => ({ recordsDisplay: 0 }) },
    ajax: { params: () => ({}), reload: () => {} },
    on: () => none, off: () => none, search: () => none, draw: () => none,
  };
  $.fn.registerTable = function(onSelect, opts) {
    return this.is('#' + list.table) ? real.call(this, onSelect, opts) : none;
  };
  $.ajax = (options) => {
    const request = $.Deferred();
    request.abort = () => {};
    // A table that asks the server for its rows, or the catalog of downloads.
    if (options.data && options.data.draw) {
      page.requests.push(options.data);
      options.success({ draw: options.data.draw, recordsTotal: ROWS, recordsFiltered: ROWS, data: rows.slice(0, 25) });
    } else if (options.data && options.data.fosChannel) {
      page.requests.push(options.data);
      request.resolve({ status: 'ready', tag: '', companions: [], data: files });
    }
    return request;
  };
  // The date filter needs the first two.
  ['../moment.min.js', '../dataTables.dateTime.min.js', list.script].forEach((file) => win.eval(fs.readFileSync(scripts + file, 'utf8')));
  await settle();
  page.table = $('#' + list.table).DataTable();
  page.count = (what) => $(page.table.table().container()).find(what).length;
  // The text of a column in the first row on the page, or null when it is hidden.
  page.cell = (column) => {
    const at = page.table.column(column).index('visible');
    return at === null ? null : $('#' + list.table + ' tbody tr').first().children().eq(at).text();
  };
  page.sort = async (column) => {
    $(page.table.column(column).header()).trigger('click');
    await settle();
  };
  page.button = async (name) => {
    $(page.table.buttons().nodes()).filter((i, node) => $(node).text().trim() === name).trigger('click');
    await settle();
  };
  // The field by which the last request sorts.
  page.sortedBy = () => {
    const last = page.requests[page.requests.length - 1];
    return last.order.map((by) => last.columns[by.column].data);
  };
  return page;
};

(async () => {
  for (const list of lists) {
    for (const mode of ['infinite', 'paged']) {
      const p = await open(list, mode);
      const name = list.name + ', ' + mode + ': ';
      const scrolls = mode === 'infinite';
      check(name + 'Scroller, the length menu and the page bar', [scrolls, scrolls ? 0 : 1, scrolls ? 0 : 1],
        [p.table.init().scroller === true && !!p.table.settings()[0].oScroller, p.count('.dt-length'), p.count('.dt-paging')]);
      check(name + 'no heading row', 0, p.count('tr.dtrg-group'));
      const text = p.cell(list.column);
      check(name + 'the former heading is in the column ' + list.titles[list.column], true,
        p.table.column(list.column).visible() && (list.text instanceof RegExp ? list.text.test(text) : list.text === text));
      check(name + 'no script error', [], p.errors);

      if (list.name === 'product keys') {
        const drawn = p.requests.length;
        await p.button('Reveal keys');
        check(name + 'Reveal keys draws the list again, with the whole key', [drawn + 1, KEY], [p.requests.length, p.cell(2)]);
        await p.button('Hide keys');
        check(name + 'Hide keys draws it again, masked', [drawn + 2, MASK], [p.requests.length, p.cell(2)]);
      }
      if (list.name === 'hosts and users') {
        check(name + 'the first sort is by the host', ['hostLink'], p.sortedBy());
        await p.sort(0);
        check(name + 'a click on User Name sorts by the user name', ['username'], p.sortedBy());
        check(name + 'the hidden host name stays, for the saved layouts', ['hostname', false],
          [p.table.column(3).dataSrc(), p.table.column(3).visible()]);
      }
      if (list.table === 'dataTable') {
        const picked = () => p.table.rows({ selected: true }).data().toArray().map((row) => row.tag_name);
        const order = () => p.table.rows({ order: 'applied' }).data().toArray().map((row) => row.tag_name);
        check(name + 'the newest first', ['three', 'two', 'one'], order());
        p.$('#dataTable tbody tr').first().children().first().trigger('click');
        check(name + 'a click selects one row', ['three'], picked());
        await p.sort(0);
        check(name + 'the selected row survives a sort', [['one', 'three', 'two'], ['three'], false],
          [order(), picked(), p.$('#download-send').prop('disabled')]);
        p.$('#download-send').trigger('click');
        check(name + 'the button opens the dialog for it', [['downloadModal show'], true],
          [p.dialogs, p.$('#download-fos-build').text().startsWith('three ')]);
        p.$('#fos-update-channel').val('latest').trigger('change');
        await settle();
        check(name + 'another channel fills the list again, with no row selected', ['latest', 3, [], true],
          [p.requests[p.requests.length - 1].fosChannel, p.table.rows().count(), picked(), p.$('#download-send').prop('disabled')]);
      }
      p.win.close();
    }
  }
  finish();
})().catch((e) => {
  console.log('FAIL: ' + (e && e.stack || e));
  process.exit(1);
});
NODEEOF
