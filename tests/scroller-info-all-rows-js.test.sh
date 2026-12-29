#!/bin/bash
#
# The info line of a list whose rows all show counts all of them (#4386).
#
# Scroller computes the last row from the row height it measured, so a list of
# 20 rows that all show could say "Showing 1 to 16 of 20 entries".
#
# This runs the real DataTables, Scroller and fogGuardScroller() in jsdom
# (tests/lib/fog-page.js). jsdom has no layout, so the test gives the heights
# of the box and the row height that Scroller measured.
#
# Usage: bash tests/scroller-info-all-rows-js.test.sh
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

const win = open('<table id="list"></table>', { tables: true });
const { $ } = win;
win.fogGuardScroller();
const dt = $('#list').DataTable({
  data: Array.from({ length: 20 }, (_, i) => ({ name: 'host' + (i + 1) })),
  columns: [{ data: 'name', title: 'Name' }],
  scrollY: '660px', scroller: { rowHeight: 33 }, deferRender: true, ordering: false, autoWidth: false,
});
const scroller = dt.settings()[0].oScroller;
const box = scroller.dom.scroller;
const size = {};
['clientHeight', 'scrollHeight'].forEach(
  (name) => Object.defineProperty(box, name, { get: () => size[name] }));
const drawn = () => $(dt.table().body()).children('tr:not(.child)').length;

// The line for a box of these heights, `top` px down. Scroller measured rows
// of 40 px and a box of 620 px, so it counts 15 rows after the first one.
const line = (clientHeight, scrollHeight, top = 0) => {
  Object.assign(size, { clientHeight, scrollHeight });
  Object.assign(scroller.s, { lastScrollTop: top, topRowFloat: top / 40, baseScrollTop: 0, baseRowTop: 0 });
  Object.assign(scroller.s.heights, { row: 40, viewport: 620 });
  const before = JSON.stringify([scroller.s.heights, scroller.s.lastScrollTop, scroller.s.topRowFloat]);
  scroller._info();
  check('the numbers of Scroller are put back', before,
    JSON.stringify([scroller.s.heights, scroller.s.lastScrollTop, scroller.s.topRowFloat]));
  return $('div.dt-info').text();
};

check('the list holds its 20 rows', 20, drawn());
['jump', 'cont'].forEach((type) => {
  scroller.s.scrollType = type;
  check(type + ': all rows show', 'Showing 1 to 20 of 20 entries', line(660, 660));
  check(type + ': a list that scrolls', 'Showing 1 to 16 of 20 entries', line(660, 800));
  check(type + ': a list that is scrolled down', 'Showing 4 to 19 of 20 entries', line(660, 800, 120));
  check(type + ': a hidden list', 'Showing 1 to 16 of 20 entries', line(0, 0));
});

// A details row, with the class that Responsive gives it, is no row of the list.
dt.row(2).child('details', 'child').show();
check('the details row is open', 1, $(dt.table().body()).children('tr.child').length);
check('all rows and a details row show', 'Showing 1 to 20 of 20 entries', line(660, 660));
dt.row(2).child.hide();

// The box does not scroll, but one of the rows is not in it.
$(dt.table().body()).children('tr').last().remove();
check('a row is not in the box', 'Showing 1 to 16 of 20 entries', line(660, 660));

dt.search('no such host').draw();
check('no row matches', 'Showing 0 to 0 of 0 entries (filtered from 20 total entries)', line(660, 660));
finish();
NODEEOF
