#!/bin/bash
#
# A table with tall rows scrolls in its card, with all its rows and with no
# "entries per page" menu (#4290).
#
# This runs the real registerTable() with DataTables in jsdom
# (tests/lib/fog-page.js). It checks that:
#  - a client-side table with scroller:false holds all its rows, with no page
#    bar and no length menu, and its cells wrap;
#  - a new list sizes the lists that are open already, also when its saved
#    layout comes late, and a table with pages is not sized;
#  - a poll keeps the search, the sort, the ticks and the scroll position;
#  - its columns have whole pixels, so that a draw does not break a word;
#  - with the setting "paged" it has pages.
#
# jsdom has no layout. The heights are in list-box-height-ignores-scroll.
#
# Usage: bash tests/table-scroll-all-rows-js.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u
cd "$(dirname "$0")/.." || exit 1
if ! command -v node >/dev/null 2>&1; then
    [ -n "${CI:-}" ] && { echo "FAIL: node is not installed"; exit 1; }
    echo "SKIP: node is not installed"
    exit 0
fi

node <<'NODEEOF'
const { open, check, settle, finish } = require('./tests/lib/fog-page.js');

const ROWS = [];
for (let i = 1; i <= 60; i++) {
  ROWS.push({ id: i, name: 'node' + i, state: i % 7 ? 'Verified' : 'A long message. '.repeat(20) });
}
/** A page with the empty tables of these ids, and with this scroll mode. */
const page = (ids, mode) => {
  const win = open('<input type="hidden" id="pageLength" value="25">'
    + '<input type="hidden" id="scrollMode" value="' + (mode || '') + '"><div class="card">'
    + ids.map((id) => '<div id="box-' + id + '"><table id="' + id + '"></table></div>').join('') + '</div>', { tables: true });
  const p = { win, $: win.$, sized: [], layouts: [], held: false };
  win.fogPrefStore = () => {};
  win.fogPrefFetch = (key, done) => {
    if (p.held) {
      p.layouts.push(() => done(null, ''));
    } else {
      done(null, '');
    }
  };
  // Each cell is a fraction of a pixel wide, as in a browser.
  win.$.fn.outerWidth = function() { return this.index() ? 800.34375 : 66.65625; };
  const size = win.fogSizeScroller;
  win.fogSizeScroller = (dt, release) => {
    p.sized.push(dt.table().node().id);
    return size(dt, release);
  };
  p.add = (id, options) => win.$('#' + id).registerTable(null, Object.assign({
    data: JSON.parse(JSON.stringify(ROWS)), rowId: 'id', order: [], scroller: false, responsive: false,
    columns: [{ data: 'name', title: 'Name' }, { data: 'state', title: 'State' }],
  }, options));
  p.count = (id, sel) => win.$('#box-' + id + ' ' + sel).length;
  // Rows, scroll boxes, page bars, length menus.
  p.shape = (id) => ['#' + id + ' tbody tr', '.dt-scroll-body', '.dt-paging', '.dt-length'].map((sel) => p.count(id, sel));
  p.widths = (id) => p.$('#box-' + id + ' colgroup col').toArray().map((col) => col.style.width);
  return p;
};

(async () => {
  let p = page(['tall', 'pages', 'later']);
  const t = p.add('tall');
  await settle(p.win);
  check('all 60 rows, one scroll box, no page bar and no length menu', [60, 1, 0, 0], p.shape('tall'));
  check('the count line', 'Showing 1 to 60 of 60 entries', p.$('#box-tall .dt-info').text());
  check('the cells wrap', false, p.$('#tall').hasClass('fog-table-clip'));
  check('Scroller is off', undefined, t.settings()[0].oScroller);
  check('its columns have whole pixels, and the widest one pays', ['67px', '800px', '67px', '800px'], p.widths('tall'));
  check('it is sized when it is there', true, p.sized.includes('tall'));

  p.add('pages', { paging: true });
  await settle(p.win);
  check('paging:true keeps the pages', [25, 0, 1, 1], p.shape('pages'));
  p.sized = [];
  p.win.fogAdjustAllTables();
  check('fogAdjustAllTables() sizes the table that scrolls, and not the one with pages', ['tall'], p.sized);

  p.held = true;
  p.add('later');
  await settle(p.win);
  p.sized = [];
  p.layouts.forEach((answer) => answer());
  await settle(p.win);
  check('a list whose layout comes late is sized, and the open one again', ['later', 'tall'], Array.from(new Set(p.sized)).sort());

  // --------------------------------------------------------------- a poll
  t.search('node1').order([0, 'desc']).draw();
  t.rows('#14').select();
  const box = p.$('#box-tall .dt-scroll-body')[0];
  box.scrollTop = 120;
  const names = () => p.$('#tall tbody tr').toArray().map((tr) => tr.id);
  const before = names();
  const next = JSON.parse(JSON.stringify(ROWS));
  next[13].state = 'new';
  t.clear();
  t.rows.add(next);
  t.rows(['#14']).select();
  t.draw(false);
  await settle(p.win);
  check('a poll keeps the search and the sort', [11, before], [before.length, names()]);
  check('and the tick and the scroll position', [[14], 120], [t.rows({ selected: true }).data().toArray().map((row) => row.id), box.scrollTop]);
  check('and shows the new value', 'new', p.$('#tall tr[id="14"] td').eq(1).text());

  // --------------------------------------------------------- the other modes
  p = page(['tall'], 'paged');
  p.add('tall');
  await settle(p.win);
  check('with the setting "paged" it has pages', [25, 0, 1, 1], p.shape('tall'));
  p = page(['lines'], 'infinite');
  p.add('lines', { scroller: undefined });
  await settle(p.win);
  check('a table with no scroller option still uses Scroller, and clips', [true, true],
    [!!p.$('#lines').DataTable().settings()[0].oScroller, p.$('#lines').hasClass('fog-table-clip')]);
  check('and keeps the widths that DataTables measured', true, p.widths('lines').every((width) => parseFloat(width) % 1 > 0));
  finish();
})();
NODEEOF
