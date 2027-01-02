#!/bin/bash
#
# The address names the open tab, and a page opens the tab that it names (#4513).
#
# This runs the real page loader and the real Bootstrap tabs in jsdom
# (tests/lib/fog-page.js). Only the answers of the server are made here.
#
# Usage: bash tests/tab-in-the-address.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u
cd "$(dirname "$0")/.." || exit 1
if ! command -v node >/dev/null 2>&1; then
    [ -n "${CI:-}" ] && { echo "FAIL: node is not installed"; exit 1; }
    echo "SKIP: node is not installed"
    exit 0
fi

node <<'NODEEOF'
const fs = require('fs');
const fog = require('./tests/lib/fog-page.js');
const { check, finish, until } = fog;
const wait = (ms) => new Promise((done) => setTimeout(done, ms));
const js = 'packages/web/management/js/';
const host = '?node=host&sub=edit&id=1';

const tabs = (items) => '<ul class="nav nav-tabs">' + items.map(([id], i) =>
  '<li class="nav-item"><a class="nav-link' + (i ? '' : ' active') + '" data-bs-toggle="tab" href="#' + id + '">' + id + '</a></li>').join('')
  + '</ul><div class="tab-content">' + items.map(([id, body], i) =>
  '<div class="tab-pane' + (i ? '' : ' active') + '" id="' + id + '">' + (body || '') + '</div>').join('') + '</div>';
const page = tabs([['general'], ['software'], ['outer', tabs([['inner-one'], ['inner-two']])]])
  + '<div class="modal">' + tabs([['dialog-one'], ['dialog-two']]) + '</div>';

const open = async (address, answers = {}) => {
  const win = fog.open('<a class="ajax-page-link" id="home" href="../management/index.php?node=home">Home</a>'
    + '<a class="ajax-page-link" id="host" href="../management/index.php' + host + '">Host</a>'
    + '<div id="ajaxPageWrapper">' + page + '</div><div id="scripts"></div>', { address });
  // After jQuery, so its events reach the handlers as in a browser.
  win.eval(fs.readFileSync(js + 'bootstrap5.bundle.min.js', 'utf8'));
  win.eval(fs.readFileSync(js + 'fog/bootstrap-jquery-shim.js', 'utf8'));
  win.$.fx.off = true;
  const tab = { win, opened: [] };
  win.$.ajax = (url) => {
    const request = win.$.Deferred();
    const isHost = /node=host/.test(url);
    setTimeout(() => request.resolve(isHost ? page : 'home', 'success', {
      getResponseHeader: (name) => {
        if (/Once|Common/.test(name)) { return '[]'; }
        if (name === 'X-FOG-JavaScripts') { return isHost ? '["page.js"]' : '[]'; }
        return name === 'X-FOG-Stylesheets' ? '[]' : null;
      },
    }), 5);
    return Object.assign(request.promise(), { abort: () => {} });
  };
  if (win.document.readyState !== 'complete') {
    await new Promise((done) => win.addEventListener('load', done));
  }
  await wait(20);
  return Object.assign(tab, {
    show: async (id) => { win.$('[href="#' + id + '"]').tab('show'); await wait(20); },
    active: () => win.$('#ajaxPageWrapper .tab-pane.active').not('.modal .tab-pane').toArray().map((el) => el.id),
    address: () => win.location.search + win.location.hash,
    go: async (move) => { move(); await wait(40); },
    // jsdom does not run the script of the page: this is its end.
    scriptsRun: async () => {
      const script = win.document.querySelector('#scripts script:last-child');
      win.$('[href="#software"]').on('shown.bs.tab', () => tab.opened.push('software'));
      script.dispatchEvent(new win.Event('load'));
      await wait(20);
    },
    text: () => win.document.getElementById('ajaxPageWrapper').textContent,
  });
};

(async () => {
  let tab = await open(host);
  const entries = tab.win.history.length;
  await tab.show('software');
  check('a click on a tab writes its name into the address', host + '#software', tab.address());
  check('in place', entries, tab.win.history.length);
  await tab.show('dialog-two');
  check('a tab in a dialog does not', host + '#software', tab.address());

  await tab.go(() => tab.win.document.getElementById('home').click());
  check('another page has its own address', ['?node=home', 'home'], [tab.address(), tab.text()]);
  await tab.go(() => tab.win.history.back());
  check('Back waits for the scripts of the page', ['general'], tab.active().slice(0, 1));
  await tab.scriptsRun();
  check('then it opens the tab, and the page sees it open', ['software', 'software'],
    [tab.active()[0], tab.opened[0]]);
  check('the address keeps it', host + '#software', tab.address());
  await tab.go(() => tab.win.history.forward());
  await tab.go(() => tab.win.document.getElementById('host').click());
  await tab.scriptsRun();
  check('a menu click opens the first tab', [host, 'general'], [tab.address(), tab.active()[0]]);

  tab = await open(host + '#inner-two');
  check('a direct address opens a tab in a tab', ['outer', 'inner-two'], tab.active());
  check('and keeps its name', host + '#inner-two', tab.address());
  await tab.show('general');
  await tab.show('outer');
  check('the outer tab again names the open tab inside it', host + '#inner-two', tab.address());

  tab = await open(host + '#no-such-tab');
  check('a wrong name opens the first tab', 'general', tab.active()[0]);
  await tab.go(() => { tab.win.location.hash = '#software'; });
  check('a # typed on the open page opens that tab', 'software', tab.active()[0]);
  await tab.go(() => { tab.win.location.hash = '#no-such-tab'; });
  check('a wrong name there opens the first tab', 'general', tab.active()[0]);

  // The same page twice in the history, without and with a tab.
  tab = await open(host);
  await tab.go(() => { tab.win.location.hash = '#software'; });
  await tab.go(() => tab.win.history.back());
  check('Back to the same page without a # opens the first tab', 'general', tab.active()[0]);

  tab = await open(host);
  await tab.show('software');
  await tab.go(() => { tab.win.location.hash = ''; });
  check('a click on a link to # changes no tab', 'software', tab.active()[0]);

  tab = await open(host + '#late-two');
  tab.win.$('#ajaxPageWrapper').append(tabs([['late-one'], ['late-two']]));
  tab.win.$.openNamedTab();
  await wait(20);
  check('a page that draws its tabs later can open the named one', 'late-two', tab.active().pop());
  finish();
})();
NODEEOF
