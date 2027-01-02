#!/bin/bash
#
# A page that calls the API itself shows an internal error in the words of the
# page (#4556). The API answer is frozen: it says "Quote the reference in
# instance", which is a name in the answer.
#
# Runs the real fog.common.js, theme.js and fog.filters.js in jsdom
# (tests/lib/fog-page.js) and answers each request of the seven places.
#
# Usage: bash tests/api-error-on-a-page-js.test.sh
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
const { open, check, finish } = require('./tests/lib/fog-page.js');
const js = 'packages/web/management/js/fog/';

const id = '0123456789abcdef0123456789abcdef';
const ofApi = 'An internal error occurred. Quote the reference in instance to the administrator.';
// Another language, so nothing but the text of the shell can pass.
const ofPage = 'Interner <b>Fehler</b>. Nennen Sie die Referenz.';
const problem = (text, more) => ({
  type: 'x', title: 'Internal error', status: 500, detail: text,
  instance: 'urn:fog:request:' + id, code: 'server.internal', error: text, ...more,
});
const shell = '<input type="hidden" id="internalErrorText" value="' + ofPage.replace(/</g, '&lt;') + '">';
const reference = '\nReference: ' + id;

(async () => {
  // ---- which text is replaced.
  let win = open(shell);
  const text = body => win.$.apiErrorText(body);
  ['server.internal', 'server.database'].forEach(code =>
    check(code + ' of the API: the text of the page', ofPage + reference, text(problem(ofApi, { code }))));
  check('a page that counts its rows has the same code: its text stays', '2 decided, 1 not: pc9: x' + reference,
    text({ title: 'x', error: '2 decided, 1 not: pc9: x', code: 'server.internal', instance: 'urn:fog:request:' + id }));
  check('a detail that differs: the text stays', 'Mine.' + reference, text(problem('Mine.', { detail: 'Other.' })));
  const noted = '4 hosts were deleted, but the group was not. ' + ofPage;
  check('a page answer with a text before the sentence stays', noted + reference, text(problem(noted)));
  check('another code: the text stays', 'Busy.', text(problem('Busy.', { code: 'server.busy' })));
  win = open('');
  check('a page with no shell text keeps what it got', ofApi + reference, text(problem(ofApi)));
  win = open(shell + '<input type="hidden" id="errorReferenceText" value="Referenz">');
  check('the shell translates the reference label', ofPage + '\nReferenz: ' + id, text(problem(ofApi)));
  check('a malformed instance cannot add text to the reference', ofPage, text(problem(ofApi, { instance: 'urn:fog:request:' + id + '\n' })));

  // ---- the seven places.
  win = open(shell
    + '<span id="themePref" data-theme-pref=""></span><a href="#" data-theme-choice="dark"></a>'
    + '<div id="prefsModal"><select id="tzSelect"></select><select id="langSelect"></select>'
    + '<select id="timeFormatSelect"></select><button id="tzSave"></button></div>');
  const { $, document } = win;
  if (document.readyState === 'loading') {
    await new Promise(done => document.addEventListener('DOMContentLoaded', done));
  }
  // A script that waits for DOMContentLoaded starts when it is evaluated.
  const add = document.addEventListener;
  document.addEventListener = function(type, fn, ...more) {
    return type === 'DOMContentLoaded' ? fn() : add.call(document, type, fn, ...more);
  };
  ['theme.js', 'fog.filters.js'].forEach(file => win.eval(fs.readFileSync(js + file, 'utf8')));
  win.bootstrap = { Modal: { getOrCreateInstance: () => ({ show: () => {} }) } };
  win.fogStateKey = () => 'grid.host';
  win.confirm = () => true;
  win.prompt = () => 'New name';
  $.debugLog = () => {};
  let shown = [];
  $.notify = (title, body, type) => shown.push([title, body, type]);

  // The lists of the filter dialog load, and every other request fails.
  let shares = false;
  $.ajaxTransport('+*', options => ({
    send: (headers, complete) => {
      const good = options.type === 'GET' && (/savedfilters\?/.test(options.url)
        ? { filters: [{ id: 5, name: 'Dell', mine: true, source: 'mine' }] }
        : (/savedfiltertargets/.test(options.url) ? {} : (shares && { shares: { users: [], groups: [], roles: [] } })));
      complete(good ? 200 : 500, 'x', { text: JSON.stringify(good || problem(ofApi)) }, 'Content-Type: application/json');
    },
    abort: () => {},
  }));
  const dt = { settings: () => [{}], searchBuilder: { getDetails: () => ({ criteria: [1] }) } };
  const button = name => $('#fogFilterModal button').filter((i, b) => $(b).text() === name)[0];
  const place = (what, act) => {
    shown = [];
    act();
    check(what, [['Internal error', ofPage + reference, 'error']], shown);
  };
  const filters = (what, act) => place(what, () => { win.fogSavedFilters.open(dt); act(); });

  place('the choice of a theme', () => $('[data-theme-choice]')[0].click());
  place('the preferences', () => $('#tzSave')[0].click());
  filters('the save of a filter', () => {
    $('#fogFilterModal input[type=text]').val('Mine');
    button('Save').click();
  });
  filters('the new name of a filter', () => button('Rename').click());
  filters('the delete of a filter', () => button('Delete').click());
  filters('the shares of a filter', () => button('Share').click());
  shares = true;
  filters('the save of the shares', () => { button('Share').click(); button('Save sharing').click(); });

  // ---- the create form of a tab, which a page answers.
  $('body').append('<button id="host-group-create" data-create-node="group"></button>'
    + '<div id="host-group-createModal"><div id="host-group-create-form"></div><button id="host-group-create-send"></button></div>');
  $.registerCreateAndAssociate('host-group', {});
  shares = false;
  shown = [];
  $('#host-group-createModal').trigger('show.bs.modal');
  check('the create form', [['Error', ofPage + reference, 'error']], shown);
  finish();
})().catch(e => {
  console.log('FAIL: ' + e.stack);
  process.exit(1);
});
NODEEOF
