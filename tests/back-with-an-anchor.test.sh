#!/bin/bash
#
# Back and Forward show the page of the address, also when it has a # (#4137).
#
# window.onpopstate took each address with a # for a jump on the same page and
# stopped. So Back to a page that was opened with a # changed the address, and
# the other page stayed on the screen.
#
# This runs the real page loader of fog.common.js in jsdom, with the real
# jQuery and the browser history of jsdom. Only the answers of the server are
# made here.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node or jsdom missing the test FAILS if CI is set, and
# prints SKIP otherwise.
#
# Usage: bash tests/back-with-an-anchor.test.sh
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
const from = src.indexOf('  var ajaxPageLoading = false;');
const to = src.indexOf('  function renderPage(req){', from);
if (from < 0 || to < 0) {
  console.log('FAIL: the page loader was not found in fog.common.js');
  process.exit(1);
}
const base = 'https://fog.example/fog/management/index.php';
const menu = ['home', 'image'];

// One browser tab, opened on an address. The server answers each load at once,
// unless `hold` is set. `scripts` is the hash that the scripts of the last
// loaded page saw: they open the tab that it names.
const open = (address) => {
  const win = new JSDOM('<!doctype html><body><ul class="sidebar-menu">'
    + '<li class="nav-item"><a class="nav-link" id="group" href="#">Group</a><ul class="nav-treeview">'
    + menu.map((n) => '<li class="nav-item"><a class="nav-link ajax-page-link" id="' + n
      + '" href="../management/index.php?node=' + n + '">' + n + '</a></li>').join('')
    + '</ul></li></ul><div id="ajaxPageWrapper">first</div></body>', {
    url: base + address, runScripts: 'outside-only',
  }).window;
  win.eval(fs.readFileSync(js + 'jquery.min.js', 'utf8'));
  const tab = { win, loads: [], hold: false, held: null, scripts: null };
  win.$.fn.setLoading = function() { return this; };
  win.$.fn.animate = function() { return this; };
  win.$.xhrPool = { abortAll: () => {} };
  win.$.ajax = (url) => {
    const target = new win.URL(url, win.location.href);
    const request = win.$.Deferred();
    const answer = () => request.resolve(target.search, 'success', {
      getResponseHeader: (name) => (name === 'X-FOG-Stylesheets' ? '[]' : null),
    });
    tab.loads.push(target.search);
    if (tab.hold) {
      tab.held = answer;
    } else {
      win.setTimeout(answer, 0);
    }
    return request.promise();
  };
  win.rendered = () => { tab.scripts = win.location.hash; };
  win.eval('(function($) { function reinitialize() {} function clearAllIntervals() {}'
    + 'function renderPage() { window.rendered(); }' + src.slice(from, to) + '})(jQuery);');
  const settle = () => new Promise((done) => setTimeout(done, 40));
  return Object.assign(tab, {
    click: async (id) => { win.document.getElementById(id).click(); await settle(); },
    jump: async (hash) => { win.location.hash = hash; await settle(); },
    back: async () => { win.history.back(); await settle(); },
    forward: async () => { win.history.forward(); await settle(); },
    shows: () => win.document.getElementById('ajaxPageWrapper').textContent,
    address: () => win.location.search + win.location.hash,
    active: () => [...win.document.querySelectorAll('.nav-link.active')].map((a) => a.id),
  });
};

let failures = 0;
function check(name, want, got) {
  const ok = JSON.stringify(want) === JSON.stringify(got);
  failures += ok ? 0 : 1;
  console.log((ok ? 'ok: ' : 'FAIL: ') + name
    + (ok ? '' : ': want ' + JSON.stringify(want) + ', got ' + JSON.stringify(got)));
}

(async () => {
  const host = '?node=host&sub=edit&id=1';
  let tab = open(host + '#host-firmware');
  await tab.click('image');
  await tab.back();
  check('Back to a page that was opened with a #', [host + '#host-firmware', host], [tab.address(), tab.shows()]);
  check('its scripts see the #, so they open the tab', '#host-firmware', tab.scripts);
  await tab.forward();
  check('and Forward from it', ['?node=image', '?node=image'], [tab.address(), tab.shows()]);

  tab = open('?node=home#');
  await tab.click('image');
  await tab.back();
  check('Back to a menu page with an empty #', '?node=home', tab.shows());
  check('marks its menu entry and the group above it', ['group', 'home'], tab.active());

  tab = open(host);
  await tab.jump('#a');
  await tab.jump('#b');
  await tab.back();
  await tab.back();
  await tab.forward();
  check('a jump on the first page, Back and Forward load nothing', [[], 'first', host + '#a'],
    [tab.loads, tab.shows(), tab.address()]);

  tab = open(host);
  await tab.click('image');
  await tab.jump('#a');
  await tab.back();
  check('nor a jump on a page from the menu', [['?node=image'], '?node=image'], [tab.loads, tab.shows()]);
  await tab.forward();
  await tab.click('home');
  await tab.back();
  check('Back to a jump on another page loads that page', ['?node=image#a', '?node=image'], [tab.address(), tab.shows()]);

  // An overview page puts the selected item in the address by itself.
  tab = open('?node=image&sub=overview&id=1');
  tab.win.history.replaceState(null, '', '?node=image&sub=overview&id=5');
  await tab.jump('#a');
  await tab.back();
  check('a jump on a page that changed its own address loads nothing', [], tab.loads);

  // The address moved before the page did: the same address is not enough.
  tab = open(host + '#a');
  await tab.click('image');
  tab.hold = true;
  await tab.back();
  await tab.forward();
  tab.held();
  check('Forward before Back has loaded shows the page of the address', ['?node=image', '?node=image'],
    [tab.address(), tab.shows()]);
  process.exit(failures ? 1 : 0);
})();
NODEEOF
