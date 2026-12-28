#!/bin/bash
#
# Back and Forward show the page of the address, also when it has a # (#4137).
#
# window.onpopstate took each address with a # for a jump on the same page and
# stopped. So Back to a page that was opened with a # changed the address, and
# the other page stayed on the screen.
#
# This runs the real page loader in jsdom (tests/lib/fog-page.js), on the
# browser history of jsdom. Only the answers of the server are made here.
#
# Usage: bash tests/back-with-an-anchor.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u
cd "$(dirname "$0")/.." || exit 1
if ! command -v node >/dev/null 2>&1; then
    [ -n "${CI:-}" ] && { echo "FAIL: node is not installed"; exit 1; }
    echo "SKIP: node is not installed"
    exit 0
fi

node <<'NODEEOF'
const fog = require('./tests/lib/fog-page.js');
const { check, finish } = fog;
const menu = ['home', 'image'];

// One browser tab, opened on an address. The server answers a load at once,
// or on answer() when `hold` is set. `scripts` is the hash that the scripts of
// the last loaded page find: they open the tab that it names.
const open = (address) => {
  const win = fog.open('<ul class="sidebar-menu">'
    + '<li class="nav-item"><a class="nav-link" id="group" href="#">Group</a><ul class="nav-treeview">'
    + menu.map((n) => '<li class="nav-item"><a class="nav-link ajax-page-link" id="' + n
      + '" href="../management/index.php?node=' + n + '">' + n + '</a></li>').join('')
    + '</ul></li></ul><div id="ajaxPageWrapper">first</div><div id="scripts"></div>', { address });
  const tab = { win, loads: [], hold: false, answer: null, scripts: null };
  win.$.fx.off = true;
  win.$.ajax = (url) => {
    const target = new win.URL(url, win.location.href);
    const request = win.$.Deferred();
    const entry = {
      fogMethod: 'GET',
      abort: () => request.reject({}, 'abort'),
    };
    request.always(() => {
      win.$.xhrPool.pool = win.$.xhrPool.pool.filter((other) => other !== entry);
    });
    win.$.xhrPool.pool.push(entry);
    tab.loads.push(target.search);
    tab.answer = () => request.resolve(target.search, 'success', {
      getResponseHeader: (name) => {
        // The loader reads the version when it is about to add the scripts.
        if (name === 'X-FOG-BCacheVer') {
          tab.scripts = win.location.hash;
        }
        return /Stylesheets|JavaScripts/.test(name) ? '[]' : null;
      },
    });
    return request.promise();
  };
  const answered = () => {
    if (!tab.hold && tab.answer) {
      tab.answer();
      tab.answer = null;
    }
  };
  // The browser changes the address, tells the loader, and then this.
  const moved = (move) => new Promise((done) => {
    win.addEventListener('popstate', done, { once: true });
    move();
  }).then(answered);
  return Object.assign(tab, {
    click: (id) => { win.document.getElementById(id).click(); answered(); },
    jump: (hash) => moved(() => { win.location.hash = hash; }),
    back: () => moved(() => win.history.back()),
    forward: () => moved(() => win.history.forward()),
    shows: () => win.document.getElementById('ajaxPageWrapper').textContent,
    address: () => win.location.search + win.location.hash,
    active: () => [...win.document.querySelectorAll('.nav-link.active')].map((a) => a.id),
  });
};

(async () => {
  const host = '?node=host&sub=edit&id=1';
  let tab = open(host + '#host-firmware');
  tab.click('image');
  await tab.back();
  check('Back to a page that was opened with a #', [host + '#host-firmware', host], [tab.address(), tab.shows()]);
  check('its scripts see the #, so they open the tab', '#host-firmware', tab.scripts);
  await tab.forward();
  check('and Forward from it', ['?node=image', '?node=image'], [tab.address(), tab.shows()]);

  tab = open('?node=home#');
  tab.click('image');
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
  tab.click('image');
  await tab.jump('#a');
  await tab.back();
  check('nor a jump on a page from the menu', [['?node=image'], '?node=image'], [tab.loads, tab.shows()]);
  await tab.forward();
  tab.click('home');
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
  tab.click('image');
  tab.hold = true;
  await tab.back();
  await tab.forward();
  tab.answer();
  check('Forward before Back has loaded shows the page of the address', ['?node=image', '?node=image'],
    [tab.address(), tab.shows()]);

  tab = open(host);
  tab.hold = true;
  tab.click('image');
  await tab.jump('#a');
  tab.answer();
  check('a jump while a menu click loads does not stop the click', [['?node=image'], '?node=image', '?node=image'],
    [tab.loads, tab.address(), tab.shows()]);
  finish();
})();
NODEEOF
