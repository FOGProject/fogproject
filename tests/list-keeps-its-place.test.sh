#!/bin/bash
#
# A list opens at the place where the person left it, and shows rows there,
# also when the number of rows changed since.
#
# A shorter list opened empty, with "Showing 212 to 180 of 180 entries". A
# column adjust during a refresh moved the box to the top, but not the rows.
#
# This runs the real registerTable() in jsdom (tests/lib/fog-page.js), with the
# real DataTables. jsdom has no layout, so the test gives the sizes: a row is
# 30 px high and the box shows 10 rows. The server is made here.
#
# Usage: bash tests/list-keeps-its-place.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u
cd "$(dirname "$0")/.." || exit 1
if ! command -v node >/dev/null 2>&1; then
    [ -n "${CI:-}" ] && { echo "FAIL: node is not installed"; exit 1; }
    echo "SKIP: node is not installed"
    exit 0
fi

node <<'NODEEOF'
const { open, check, finish } = require('./tests/lib/fog-page.js');
const ROW = 30;
const VIEW = 10;
const wait = (ms) => new Promise((done) => { setTimeout(done, ms); });

// Wait for what the page must show, and give what it shows in the end. Its
// timers need more time on a busy machine.
const until = async (want, read) => {
  for (let i = 0; i < 100 && JSON.stringify(read()) !== JSON.stringify(want); i++) {
    await wait(50);
  }
  return read();
};

// One list with `rows` rows, opened with the saved layout `saved`.
const list = async (mode, rows, saved, hidden = false) => {
  const win = open('<input type="hidden" id="scrollMode" value="' + mode + '">'
    + '<table id="t"><thead><tr><th>Name</th></tr></thead></table>', { tables: true });
  const proto = win.HTMLElement.prototype;
  const isBox = (node) => node.classList.contains('dt-scroll-body');
  const size = (name, read) => Object.defineProperty(proto, name, { configurable: true, get: read });
  proto.getClientRects = () => (hidden ? [] : [{}]);
  size('clientHeight', function() { return isBox(this) ? ROW * VIEW : 0; });
  size('scrollHeight', function() {
    // Scroller gives the box its full height with an empty div.
    const force = isBox(this) && this.querySelector(':scope > div');
    return isBox(this) ? Math.max(ROW * VIEW, (force && parseFloat(force.style.height)) || 0) : 0;
  });
  // A browser keeps the position inside the box.
  let top = 0;
  Object.defineProperty(proto, 'scrollTop', {
    configurable: true,
    get: function() { return isBox(this) ? top : 0; },
    set: function(value) {
      if (isBox(this)) {
        top = Math.max(0, Math.min(value, this.scrollHeight - this.clientHeight));
      }
    },
  });
  const sizeList = win.fogSizeScroller;
  win.fogColumnsAligned = () => true;
  win.fogSizeScroller = win.fogBindTableAutosize = win.fogMeasureScroller = () => false;
  const page = { rows, asked: [], hold: false, answer: null };
  const table = win.$('#t').registerTable(null, {
    serverSide: true,
    columns: [{ data: 'name' }],
    order: [[0, 'asc']],
    scrollY: ROW * VIEW + 'px',
    scroller: mode === 'infinite' ? { rowHeight: ROW, serverWait: 0 } : false,
    pageLength: 25,
    stateLoadCallback: () => saved || null,
    stateSaveCallback: (settings, data) => { page.saved = JSON.parse(JSON.stringify(data)); },
    ajax: (data, done) => {
      page.asked.push(data.start);
      page.answer = () => done({
        draw: data.draw,
        recordsTotal: page.rows,
        recordsFiltered: page.rows,
        data: Array.from({ length: Math.max(0, Math.min(data.length, page.rows - data.start)) },
          (_, i) => ({ name: 'pc-' + (data.start + i) })),
      });
      if (!page.hold) { setTimeout(page.answer, 0); }
    },
  });
  await wait(120);
  const box = win.document.querySelector('.dt-scroll-body');
  return Object.assign(page, {
    table,
    wait,
    scroll: async (row) => { box.scrollTop = row * ROW; win.$(box).trigger('scroll'); await wait(400); },
    // The tab opens: the box is at the top, and the sizing pass runs.
    show: () => { hidden = false; box.scrollTop = 0; win.$(box).trigger('scroll'); sizeList(table); },
    refresh: async () => { table.draw(false); await wait(150); },
    // The first and the last row in view. A row that is not loaded is null.
    view: () => {
      if (mode === 'paged') {
        const names = table.rows().data().toArray().map((row) => row.name);
        return [names[0] || null, names[names.length - 1] || null];
      }
      const start = table.settings()[0]._iDisplayStart;
      return [0, Math.min(VIEW, page.rows) - 1].map((i) => {
        const row = table.row(Math.round(top / ROW) + i - start).data();
        return row ? row.name : null;
      });
    },
  });
};
const reopened = async (mode, left, place, rows) => {
  const before = await list(mode, left);
  if (mode === 'paged') {
    before.table.page('last').draw(false);
    await wait(100);
  } else {
    await before.scroll(place);
  }
  before.table.state.save();
  return list(mode, rows, before.saved);
};

(async () => {
  const cases = [
    ['the same number of rows, at the end', 'infinite', 230, 220, 230, ['pc-220', 'pc-229']],
    ['the same number of rows, in the middle', 'infinite', 230, 100, 230, ['pc-100', 'pc-109']],
    ['the place is just past the end', 'infinite', 230, 220, 215, ['pc-205', 'pc-214']],
    ['the place is far past the end', 'infinite', 230, 220, 60, ['pc-50', 'pc-59']],
    ['fewer rows than the box shows', 'infinite', 230, 220, 4, ['pc-0', 'pc-3']],
    ['no rows', 'infinite', 230, 220, 0, [null, null]],
    ['more rows', 'infinite', 120, 110, 400, ['pc-110', 'pc-119']],
    ['a list with pages, its page is gone', 'paged', 230, 0, 60, ['pc-0', 'pc-24']],
    ['a list with pages, its page is there', 'paged', 230, 0, 230, ['pc-225', 'pc-229']],
  ];
  for (const [name, mode, left, place, rows, want] of cases) {
    const page = await reopened(mode, left, place, rows);
    check('open: ' + name, want, await until(want, page.view));
    // Once to open, and once more when the place needs other rows.
    await wait(200);
    check('  with no more than two requests', true, page.asked.length <= 2);
  }

  let page = await reopened('infinite', 120, 110, 400);
  // The second request is the one for the rows after the old end.
  await until(2, () => page.asked.length);
  await page.scroll(125);
  check('more rows: the rows after the old end are there', ['pc-125', 'pc-134'], await until(['pc-125', 'pc-134'], page.view));

  page = await list('infinite', 230);
  await page.scroll(100);
  await until(['pc-100', 'pc-109'], page.view);
  page.hold = true;
  page.table.draw(false);
  page.table.columns.adjust();
  page.hold = false;
  page.answer();
  await wait(100);
  check('a column adjust during a refresh keeps the place', ['pc-100', 'pc-109'], await until(['pc-100', 'pc-109'], page.view));
  await page.scroll(220);
  await until(['pc-220', 'pc-229'], page.view);
  page.rows = 150;
  await page.refresh();
  await wait(200);
  check('a refresh with fewer rows shows the last rows', ['pc-140', 'pc-149'], await until(['pc-140', 'pc-149'], page.view));
  page.table.order([[0, 'desc']]).draw();
  await wait(150);
  check('a new sort starts at the top', ['pc-0', 'pc-9'], await until(['pc-0', 'pc-9'], page.view));

  // A refresh before the answer of a new sort or search brings that one too.
  const news = {
    sort: (table) => table.order([[0, 'desc']]).draw(),
    search: (table) => table.search('pc').draw(),
  };
  for (const [name, change] of Object.entries(news)) {
    page = await list('infinite', 230);
    await page.scroll(150);
    await until(['pc-150', 'pc-159'], page.view);
    page.hold = true;
    change(page.table);
    page.table.draw(false);
    page.table.columns.adjust();
    page.hold = false;
    page.answer();
    check('a refresh during a new ' + name + ' starts at the top', ['pc-0', 'pc-9'],
      await until(['pc-0', 'pc-9'], page.view));
  }

  for (const [rows, want] of [[230, ['pc-200', 'pc-209']], [60, ['pc-50', 'pc-59']]]) {
    const before = await list('infinite', 230);
    await before.scroll(200);
    await until(['pc-200', 'pc-209'], before.view);
    before.table.state.save();
    page = await list('infinite', rows, before.saved, true);
    page.show();
    check('a list in a hidden tab, now with ' + rows + ' rows', want, await until(want, page.view));
  }
  // A person without a right gets a page with no table for it. The script of
  // the page sets up all the lists, and must go on.
  let error = '';
  try {
    open('<p></p>', { tables: true }).$('#none').registerTable(null, { columns: [{ data: 'name' }] });
  } catch (problem) {
    error = String(problem);
  }
  check('a list that is not on the page stops nothing', '', error);
  finish();
})();
NODEEOF
