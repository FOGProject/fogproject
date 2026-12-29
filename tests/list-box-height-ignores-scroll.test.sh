#!/bin/bash
#
# The height of a list box does not depend on how far the page is scrolled
# (#4133).
#
# fogSizeScroller() gives the box what is left of the window below its top. The
# top is the one with nothing scrolled, so a resize on a scrolled page (a phone
# that turns) gives the same height.
#
# This runs the real fogSizeScroller() in jsdom (tests/lib/fog-page.js). jsdom
# has no layout, so the test gives the positions: each box is at a fixed place
# in its scroller, less what that scroller has scrolled.
#
# A table with all its rows in the page gets the same height. When its card
# shows more than one list, each list gets the start height instead (#4290).
#
# A Scroller table with scrollFixed keeps its own start height, and Scroller is
# still measured (#4299).
#
# Usage: bash tests/list-box-height-ignores-scroll.test.sh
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

const list = (id) => '<div class="card" id="' + id + '"><div class="dt-container">'
  + '<div class="dt-scroll-body"></div></div></div>';
const win = open('<main class="app-main">' + list('page') + '</main>'
  + '<div class="modal" style="position: fixed">' + list('modal') + '</div>');
win.fogColumnsAligned = () => true;
const doc = win.document;
const page = doc.documentElement;
const main = doc.querySelector('.app-main');
const modal = doc.querySelector('.modal');
win.innerHeight = 700;

// The box starts 300 px down and the card ends 60 px below it.
const height = (id) => {
  const card = doc.getElementById(id);
  const body = card.querySelector('.dt-scroll-body');
  const moved = () => (id === 'modal' ? modal.scrollTop : page.scrollTop + main.scrollTop);
  body.getClientRects = () => [1];
  body.getBoundingClientRect = () => ({ top: 300 - moved(), bottom: 500 - moved() });
  card.getBoundingClientRect = () => ({ top: 200 - moved(), bottom: 560 - moved() });
  win.fogSizeScroller({
    init: () => ({ scroller: true }),
    table: () => ({ container: () => card.querySelector('.dt-container') }),
    settings: () => [{ _fogPostShowAdjusted: true }],
  });
  return body.style.maxHeight;
};
const same = (name, id, scrolled) => {
  [[page, scrolled.page], [main, scrolled.main], [modal, scrolled.modal]]
    .forEach(([node, by]) => { node.scrollTop = by || 0; });
  check(name, '320px', height(id));
};
same('at the top of the page', 'page', {});
same('on a scrolled page', 'page', { page: 73 });
same('in a content area that scrolls by itself', 'page', { main: 73 });
same('in a scrolled modal', 'modal', { modal: 73 });
same('in a modal over a scrolled page', 'modal', { page: 73 });

// ------------------------------- a table with all its rows in the page (#4290)
// Its options come from the real registerTable().
let options = null;
win.$.fn.DataTable = function(given) {
  options = given;
  throw new Error('stop');
};
win.$.fn.dataTable = { ext: {}, isDataTable: () => false };
const optionsOf = (given) => {
  try {
    win.$('<table>').registerTable(null, given);
  } catch (e) { /* the options are here */ }
  return options;
};
const all = optionsOf({ scroller: false });
let measured = 0;
let adjusted = 0;
win.fogColumnsAligned = () => false;
// The boxes of a card, as { name: 'shown' or 'hidden' }. Sizes the first.
const card = (boxes, start, init = all) => {
  const node = doc.createElement('div');
  node.className = 'card';
  node.innerHTML = Object.keys(boxes).map(() => '<div class="dt-container"><div class="dt-scroll-body"></div></div>').join('');
  doc.querySelector('.app-main').appendChild(node);
  node.getBoundingClientRect = () => ({ top: 200, bottom: 560 });
  const bodies = Array.from(node.querySelectorAll('.dt-scroll-body'));
  bodies.forEach((body, i) => {
    body.getClientRects = () => (Object.values(boxes)[i] === 'shown' ? [1] : []);
    body.getBoundingClientRect = () => ({ top: 300, bottom: 500 });
  });
  bodies[0].style.maxHeight = start;
  measured = 0;
  adjusted = 0;
  win.fogSizeScroller({
    init: () => init,
    table: () => ({ container: () => node.querySelector('.dt-container') }),
    settings: () => [{ _fogPostShowAdjusted: true }],
    page: { len: () => 25 },
    rows: () => ({ count: () => 0 }),
    scroller: { measure: () => { measured++; } },
    columns: { adjust: () => { adjusted++; } },
  });
  return [bodies[0].style.maxHeight, measured, adjusted];
};
[page, main, modal].forEach((node) => { node.scrollTop = 0; });
check('all rows: the same height, Scroller is not measured, the columns are aligned',
  ['320px', 0, 1], card({ one: 'shown' }, '55vh'));
check('all rows: two lists in a card get the start height again', ['55vh', 0, 1], card({ one: 'shown', two: 'shown' }, '320px'));
check('all rows: a list in a hidden tab does not count', ['320px', 0, 1], card({ one: 'shown', two: 'hidden' }, '55vh'));

// ------------------------------------ a Scroller table with scrollFixed (#4299)
const fixed = optionsOf({ scrollFixed: true, scrollHeight: '40vh' });
check('Scroller with scrollFixed: the start height again, Scroller is measured, the columns are aligned',
  ['40vh', 1, 1], card({ one: 'shown' }, '320px', fixed));
check('Scroller without it: the height that is left', ['320px', 1, 1], card({ one: 'shown' }, '40vh', optionsOf({})));
finish();
NODEEOF
