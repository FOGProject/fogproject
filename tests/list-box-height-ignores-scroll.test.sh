#!/bin/bash
#
# The height of a list box does not depend on how far the page is scrolled
# (#4133).
#
# fogSizeScroller() gives the box what is left of the window below its top. It
# read that top from the visible window, so a resize on a scrolled page (a
# phone that turns) made the box higher by the scrolled distance.
#
# This runs the real fogSizeScroller() on a real DOM (jsdom) with the real
# jQuery. jsdom has no layout, so the test gives the positions: each box is at
# a fixed place in its scroller, less what that scroller has scrolled.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node or jsdom missing the test FAILS if CI is set, and
# prints SKIP otherwise.
#
# Usage: bash tests/list-box-height-ignores-scroll.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
if ! command -v node >/dev/null 2>&1; then
    [ -n "${CI:-}" ] && { echo "FAIL: node is not installed"; exit 1; }
    echo "SKIP: node is not installed"
    exit 0
fi

FOG_TEST_ROOT="$ROOT" node <<'NODEEOF'
const fs = require('fs');
const root = process.env.FOG_TEST_ROOT;
const jsdom = require(root + '/tests/lib/find-jsdom.js')(root);
if (!jsdom) {
  console.log((process.env.CI ? 'FAIL' : 'SKIP') + ': jsdom was not found (set FOG_JSDOM_PATH)');
  process.exit(process.env.CI ? 1 : 0);
}
const { JSDOM } = jsdom;
const js = root + '/packages/web/management/js/';
const src = fs.readFileSync(js + 'fog/fog.common.js', 'utf8');
const lift = (name) => (src.match(new RegExp('^function ' + name + '\\([\\s\\S]*?\\n\\}', 'm')) || [''])[0];

const list = (id) => '<div class="card" id="' + id + '"><div class="dt-container">'
  + '<div class="dt-scroll-body"></div></div></div>';
const win = new JSDOM('<!doctype html><body><main class="app-main">' + list('page') + '</main>'
  + '<div class="modal" style="position: fixed">' + list('modal') + '</div></body>', {
  runScripts: 'outside-only',
}).window;
win.eval(fs.readFileSync(js + 'jquery.min.js', 'utf8'));
win.eval('function fogColumnsAligned() { return true; }'
  + lift('fogTopUnscrolled') + lift('fogSizeScroller') + ';window.size = fogSizeScroller;');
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
  win.size({
    init: () => ({ scroller: true }),
    table: () => ({ container: () => card.querySelector('.dt-container') }),
    settings: () => [{ _fogPostShowAdjusted: true }],
  });
  return body.style.maxHeight;
};

let failures = 0;
function check(name, id, scrolled) {
  [[page, scrolled.page], [main, scrolled.main], [modal, scrolled.modal]]
    .forEach(([node, by]) => { node.scrollTop = by || 0; });
  const got = height(id);
  const ok = got === '320px';
  failures += ok ? 0 : 1;
  console.log((ok ? 'ok: ' : 'FAIL: ') + name + (ok ? '' : ': want 320px, got ' + got));
}
check('at the top of the page', 'page', {});
check('on a scrolled page', 'page', { page: 73 });
check('in a content area that scrolls by itself', 'page', { main: 73 });
check('in a scrolled modal', 'modal', { modal: 73 });
check('in a modal over a scrolled page', 'modal', { page: 73 });
process.exit(failures ? 1 : 0);
NODEEOF
