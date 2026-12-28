#!/bin/bash
#
# The height of a list box does not depend on how far the page is scrolled
# (#4133).
#
# fogSizeScroller() gives the box what is left of the window below its top. It
# read that top from the visible window, so a resize on a scrolled page (a
# phone that turns) made the box higher by the scrolled distance.
#
# This runs the real fogSizeScroller() in jsdom (tests/lib/fog-page.js). jsdom
# has no layout, so the test gives the positions: each box is at a fixed place
# in its scroller, less what that scroller has scrolled.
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
finish();
NODEEOF
