#!/bin/bash
#
# Three lists have the toolbar of the other tables (#4202): the Images card on
# Images -> Architectures, the available kernels and the available initrds.
#
# This runs the three page scripts in jsdom (tests/lib/fog-page.js) with the
# real fog.common.js and DataTables. The Images card is the HTML that
# ImageManagement::architectures() draws on a fake database. A filter is made
# with the controls of the Filter button. Only the server is a stand-in.
#
# Usage: sh tests/lists-keep-the-shared-toolbar.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u
cd "$(dirname "$0")/.." || exit 1

missing() {
    [ -n "${CI:-}" ] && { echo "FAIL: $1 is not installed"; exit 1; }
    echo "SKIP: $1 is not installed"
    exit 0
}
command -v node >/dev/null 2>&1 || missing node
command -v php >/dev/null 2>&1 || missing php

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT

php >"$WORK/page.html" 2>"$WORK/errors" <<'PHPEOF'
<?php
require_once getcwd() . '/tests/lib/fog-test-harness.php';
FogTestHarness::boot('lists-keep-the-shared-toolbar');
$image = static function (int $id, string $name, ?string $arch, string $captured): array {
    return ['id' => $id, 'image' => $name, 'imageArch' => $arch, 'sectorsize' => 512, 'captured' => $captured, 'assigned' => 0];
};
FogTestHarness::fakeDb()->responder = static function ($sql) use ($image) {
    if (false !== strpos($sql, 'AS `captured`')) {
        return [
            $image(7, '<b>x</b>', 'x86_64', '2026-12-24 10:11:12'),
            $image(8, 'lab', 'arm64', '2026-12-24 23:00:00'),
            $image(9, 'R&D', null, '2026-12-25 01:02:03')
        ];
    }
    // One host with an image that it cannot run, for the card above.
    if (false !== strpos($sql, 'AS `hostArch`')) {
        return [['id' => 1, 'host' => 'pc', 'hostArch' => 'arm64', 'image' => 'R&D', 'imageArch' => 'x86_64']];
    }
    return null;
};
$user = (new \FOG\Items\User())->set('id', 3)->set('name', 'admin');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_permCache', [3 => ['*']]);
$page = (new \ReflectionClass(\FOG\Pages\ImageManagement::class))->newInstanceWithoutConstructor();
ob_start();
$page->architectures();
$html = ob_get_clean();
while (ob_get_level()) {
    ob_end_clean();
}
echo $html;
PHPEOF

grep -q 'architectures-images' "$WORK/page.html" || {
    echo "FAIL: ImageManagement::architectures() drew no table"
    cat "$WORK/errors"
    exit 1
}

node - "$WORK/page.html" <<'NODEEOF'
const fs = require('node:fs');
const path = require('node:path');
const fog = require('./tests/lib/fog-page.js');
const { check, finish, until } = fog;
const scripts = 'packages/web/management/js/fog/';
const toolbar = ['Filter', 'Saved filters', 'Column search', 'Column Visibility'];
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);

// A page with its script. `saved` is the layout that the server holds.
const open = (html, address, script, saved) => {
  const win = fog.open(html, { address, tables: true });
  const page = { win, $: win.$, errors: [], requests: [], posts: [], stored: null };
  win.addEventListener('error', (e) => page.errors.push(e.message));
  // jsdom has no layout, and the menu of a button asks for this.
  Object.defineProperty(win.HTMLElement.prototype, 'offsetParent', { get: () => win.document.body });
  win.$.fx.off = true;
  win.$.fn.dataTable.ext.errMode = 'throw';
  win.$.fn.modal = function() { return this; };
  win.Pace.track = (fn) => fn();
  win.fogPrefStore = (key, value) => { page.stored = value; };
  // A saved layout comes later, as it does from the server.
  win.fogPrefFetch = (key, done) => (saved ? setTimeout(() => done(null, saved)) : done(null, ''));
  win.$.ajax = (options) => {
    const request = win.$.Deferred();
    request.abort = () => {};
    page.requests.push({ options, request });
    return request;
  };
  win.$.apiCall = (method, url, data, done) => { page.posts.push([url, data]); done(null); };
  // The date filter needs the first two.
  ['../moment.min.js', '../dataTables.dateTime.min.js', script].forEach((file) => win.eval(fs.readFileSync(scripts + file, 'utf8')));
  // The buttons of page.table: another list on the page has its own.
  const buttons = () => win.$(page.table.table().container()).find('.dt-buttons button').toArray();
  page.buttons = () => buttons().map((b) => win.$(b).text().trim());
  page.button = (name) => buttons().find((b) => win.$(b).text().trim() === name);
  // Waits until the table shows these rows. `rows` is what the check reads.
  page.shows = async (rows, want) => {
    await until(() => same(rows(), want));
    // A fixed wait, so that a late error, or a late draw that loses the filter,
    // fails the check. A busy machine cannot make a check fail here: the rows
    // are there already, and a late timer only hides such a fault.
    await new Promise((done) => setTimeout(done, 500));
  };
  // Makes one rule, as a user does it.
  page.filter = async (column, condition, value) => {
    const button = page.button('Filter');
    if (!button) {
      check('the Filter button for ' + column + ', ' + condition + ' ' + value, 'Filter', page.buttons());
      return;
    }
    // This opens the panel with one empty rule.
    button.click();
    const pick = async (list, text) => {
      const option = () => win.$(list + ' option').toArray().find((o) => win.$(o).text() === text);
      await until(option);
      win.$(list).val(option() ? option().value : null).trigger('change');
    };
    await pick('.dtsb-data', column);
    await pick('.dtsb-condition', condition);
    // The panel adds the new value field at once, and takes the old one away
    // with a timer. The old one is a disabled list, and that timer can be late.
    const fields = () => win.$('.dtsb-value');
    await until(() => fields().length === 1 && !fields().prop('disabled'));
    // Equals offers the values of the column. The other conditions have a text field.
    if (fields().is('select')) {
      await pick('.dtsb-value', value);
    } else {
      fields().val(value).trigger('input');
    }
  };
  return page;
};

const images = fs.readFileSync(process.argv[2], 'utf8');
const openImages = (saved) => {
  const page = open(images, '?node=image&sub=architectures', 'image/fog.image.architectures.js', saved);
  page.table = page.$('#architectures-images').DataTable();
  page.names = () => page.table.rows({ search: 'applied' }).nodes().toArray().map((tr) => page.$(tr).find('a').text());
  page.headings = () => page.table.columns(':visible').header().toArray().map((th) => page.$(th).text());
  return page;
};

const row = (tag, arch, date) => ({
  tag_name: tag, version: '6.12', arch, type: 'FOS', date, created: Date.parse(date + ' UTC') / 1000,
  download: '../management/index.php?node=kernels&file=' + tag + '-' + arch + '&arch=' + arch,
});
const answer = (rows) => ({ status: 'ready', tag: '', companions: [], data: rows });
const openFiles = (role, saved) => {
  const page = open('<select id="fos-update-channel"><option>release</option><option>all</option></select>'
    + '<span id="fos-update-status"></span><table id="dataTable"><thead><tr><th>Tag Name</th><th>Version</th>'
    + '<th>Architecture</th><th>Type</th><th>Date</th></tr></thead></table><button id="download-send"></button>'
    + '<div id="downloadModal"><input id="' + role + '-name"><button id="confirmDownload"></button></div>',
  '?node=kernels&sub=' + role, 'kernels/fog.kernels.' + role + '.js', saved);
  page.table = page.$('#dataTable').DataTable();
  page.files = () => page.table.rows({ search: 'applied' }).data().toArray().map((r) => r.tag_name + ' ' + r.arch);
  page.last = () => page.requests[page.requests.length - 1];
  return page;
};

(async () => {
  // ------------------------------------------------------ what the page draws
  const doc = fog.open(images).document;
  const table = doc.getElementById('architectures-images');
  check('the Images table has the classes of the other tables', 'display table table-bordered table-striped', table.className);
  check('no box cuts off the menus of its toolbar', null, table.closest('.table-responsive'));
  check('the table in the form keeps its scroll box', 1, doc.querySelectorAll('.card-body.table-responsive > table').length);
  const links = [...table.querySelectorAll('tbody td:first-child a')];
  check('each name is a link with the ID of the image',
    [7, 8, 9].map((id) => '../management/index.php?node=image&sub=edit&id=' + id), links.map((a) => a.getAttribute('href')));
  check('a name with a tag is text', ['<b>x</b>', 0], [links[0] && links[0].textContent, table.querySelectorAll('b').length]);

  // ---------------------------------------------------------- the Images card
  let p = openImages();
  await fog.ready(p.win);
  check('Images: the toolbar', toolbar, p.buttons());
  check('Images: Column search is off', true, p.$(p.button('Column search')).is('.disabled, :disabled'));
  check('Images: every image, by name', ['<b>x</b>', 'lab', 'R&D'], p.names());
  await Promise.all([
    ['Image', 'Equals', 'lab', ['lab']],
    ['Image', 'Contains', 'x', ['<b>x</b>']],
    ['Image', 'Equals', 'R&D', ['R&D']],
    ['Architecture', 'Equals', 'arm64', ['lab']],
    ['Captured', 'Starts With', '2026-12-24', ['<b>x</b>', 'lab']],
  ].map(async ([column, condition, value, want]) => {
    const one = openImages();
    await fog.ready(one.win);
    await one.filter(column, condition, value);
    await one.shows(one.names, want);
    check('Images: a filter on ' + column + ', ' + condition + ' ' + value, [want, []], [one.names(), one.errors]);
  }));
  // Not a fixed wait: a table saves and shows a layout only when it is ready.
  p = openImages();
  await fog.ready(p.win);
  p.table.column(2).visible(false);
  await fog.ready(p.win);
  check('Images: the page stores the layout', true, !!p.stored);
  p = openImages(p.stored);
  await fog.ready(p.win);
  check('Images: a hidden column is hidden when the page opens again',
    ['Image', 'Architecture', 'Captured', 'Hosts assigned'], p.headings());

  // ----------------------------------------------------- kernels and initrds
  await Promise.all(['kernel', 'initrd'].map(async (role) => {
    let p = openFiles(role);
    p.last().request.resolve(answer([row('one', 'x86_64', 'December 3, 2026'), row('one', 'arm64', 'December 3, 2026')]));
    await fog.ready(p.win);
    // Their columns have a key, so a person can group them (#4303).
    check(role + ': the toolbar', toolbar.concat('Group by'), p.buttons());
    const old = openFiles(role, JSON.stringify({ time: Date.now(), fogDateSort: 1, order: [[0, 'asc']],
      fogOrder: [[{ _: 'date', sort: 'created', type: 'created' }, 'asc']] }));
    // The page asks for its rows when it has the layout.
    await until(() => old.requests.length);
    check(role + ': a page with a saved layout asks for its rows', 1, old.requests.length);
    old.last()?.request.resolve(answer([row('one', 'x86_64', 'December 3, 2026')]));
    await fog.ready(old.win);
    check(role + ': a layout from before the Date column had a name keeps its sort', [[4, 'asc']], old.table.order());
    check(role + ': Column search is off', true, p.$(p.button('Column search')).is('.disabled, :disabled'));
    await p.filter('Architecture', 'Equals', 'arm64');
    await p.shows(p.files, ['one arm64']);
    check(role + ': a filter on Architecture', ['one arm64'], p.files());

    p.$('#fos-update-channel').val('all').trigger('change');
    check(role + ': another channel asks again', [2, 'all'], [p.requests.length, p.last().options.data.fosChannel]);
    p.last().request.resolve(answer([row('two', 'x86_64', 'December 9, 2026'), row('two', 'arm64', 'December 9, 2026'),
      row('one', 'arm64', 'December 3, 2026')]));
    await p.shows(p.files, ['two arm64', 'one arm64']);
    check(role + ': the filter stays on the new rows, the newest first, with no error', [['two arm64', 'one arm64'], []], [p.files(), p.errors]);

    // The download of a ticked row, with the filter on.
    check(role + ': Download is off with no ticked row', true, p.$('#download-send').prop('disabled'));
    p.$('#dataTable tbody tr:not(.dtrg-group) td').first().trigger('click');
    check(role + ': one ticked row turns it on', [1, false], [p.table.rows({ selected: true }).count(), p.$('#download-send').prop('disabled')]);
    p.$('#download-send').trigger('click');
    p.$('#confirmDownload').trigger('click');
    check(role + ': Download gets the ticked file, then installs it', [
      ['../management/index.php?node=kernels&sub=' + role, 'two-arm64'],
      ['../management/index.php?sub=' + role + 'fetch', 'dl'],
      ['../management/index.php?sub=' + role + 'fetch', 'tftp'],
    ], p.posts.map(([url, data]) => [url, data.file || data.msg]));

    p = openFiles(role);
    p.last().request.resolve(answer([row('two', 'x86_64', 'December 9, 2026'), row('one', 'x86_64', 'December 3, 2026')]));
    await fog.ready(p.win);
    await p.filter('Date', 'Equals', 'December 3, 2026');
    await p.shows(p.files, ['one x86_64']);
    check(role + ': a filter on Date matches the text of the cell', [['one x86_64'], []], [p.files(), p.errors]);
  }));

  // --------------------------------------------------------- every other list
  const empty = fs.readdirSync(scripts, { recursive: true }).filter((file) => /\.js$/.test(file)
    && /\bbuttons\s*:\s*\[\s*\]/.test(fs.readFileSync(path.join(scripts, file), 'utf8')));
  check('no page script takes the toolbar away', [], empty);
  finish();
})().catch((e) => {
  console.log('FAIL: ' + (e && e.stack || e));
  process.exit(1);
});
NODEEOF
