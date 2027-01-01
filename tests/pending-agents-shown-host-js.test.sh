#!/bin/bash
#
# The Pending Agents list shows the host in FOG that a request is bound to,
# as text and never as markup, and an approval sends the host each ticked row
# showed (#4507). Select host is for one request with no host, and its dialog
# selects none in advance (#4510).
#
# Runs the real fog.host.pendingAgents.js in jsdom (tests/lib/fog-page.js).
# Only the table and $.apiCall() are made here.
#
# Usage: bash tests/pending-agents-shown-host-js.test.sh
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

const win = open('<form id="agent-pending-form" method="post" action="?node=host&sub=pendingAgents"'
  + ' data-host-in-fog="Host in FOG:" data-no-host="No host is chosen yet" data-mac-also-on="MAC &lt;b&gt; also on:"'
  + ' data-new-seat="New OS text" data-not-known="Not known" data-match="Matches" data-differs="Differs"'
  + ' data-pending-host="A pending host" data-no-answer="No answer" data-field="Value" data-computer="This computer" data-host="Host" data-result="Result">'
  + '<div class="dt-container"><table id="dataTable"></table></div>'
  + '<div class="btn-actionbox" data-select-hint="tick first"><div class="btn-group"><button type="button" id="approve"></button>'
  + '<button type="button" id="arrow" class="dropdown-toggle dropdown-toggle-split"></button><ul class="dropdown-menu"><li>'
  + '<button type="button" class="dropdown-item" id="selectHost" disabled data-hint-one="one only" data-hint-bound="has a host" data-hint-reason="other reason"></button>'
  + '</li></ul></div></div>'
  + '<div class="modal" id="selectHostModal"><div id="selectHostBody"></div>'
  + '<button type="button" id="confirmSelectHost" disabled></button></div>'
  + '<button type="button" id="confirmApproveModal"></button>'
  + '<button type="button" id="allowAgain"></button>'
  + '<div class="modal" id="allowAgainModal"><ul id="allowAgainRequests"></ul>'
  + '<button type="button" id="confirmAllowAgain"></button></div></form>');
const { $ } = win;
let ticked = [{ id: 7, hostID: 3, decisionVersion: '7:abc' }, { id: 8, hostID: 0, decisionVersion: '8:def' }];
let options = null;
let sent = null;
let onSelect = null;
let answer = null;
let calls = 0;
let reloads = 0;
const rows = () => ({
  ids: () => ({ toArray: () => ticked.map(r => String(r.id)) }),
  data: () => ({ toArray: () => ticked }),
  count: () => ticked.length,
});
$.fn.registerTable = (select, opts) => {
  onSelect = select;
  options = opts;
  return { rows, ajax: { reload: () => { reloads++; } } };
};
// Bootstrap is not on this page.
$.fn.modal = function() { return this; };
$.hideModal = () => {};
$.apiCall = (method, action, data, done) => { calls++; sent = { method, action, data }; answer = done; };
win.eval(fs.readFileSync('packages/web/management/js/fog/host/fog.host.pendingAgents.js', 'utf8'));

const render = options.columnDefs.find(d => d.targets === 0).render;
const cell = (row) => {
  const div = win.document.createElement('div');
  div.innerHTML = render(row.hostname, 'display', row);
  return div;
};
const bad = '<img src=x onerror=alert(1)>';
let div = cell({ hostname: 'says-pc9', hostID: 3, hostName: 'north-1' });
check('a bound row shows both names', 'says-pc9Host in FOG: north-1', div.textContent);
check('the link names the host it opens', ['north-1', true],
  [div.querySelector('a').textContent, div.querySelector('a').getAttribute('href').endsWith('&id=3')]);
div = cell({ hostname: bad, hostID: 3, hostName: bad });
check('neither name becomes markup', [0, bad + 'Host in FOG: ' + bad],
  [div.querySelectorAll('img').length, div.textContent]);
div = cell({ hostname: 'new-pc', hostID: 0, hostName: '' });
check('a row with no host says so', ['new-pcNo host is chosen yet', 0], [div.textContent, div.querySelectorAll('a').length]);
check('a search finds the host in FOG', true,
  render('says-pc9', 'filter', { hostID: 3, hostName: 'north-1' }).includes('north-1'));

// A search finds the text of a cell, and the stored value.
const reason = options.columnDefs.find(d => d.targets === 1).render;
const words = (html) => {
  const box = win.document.createElement('div');
  box.innerHTML = html.replace(/<br>/g, ' ');
  return box.textContent;
};
[
  ['a host in FOG', render, 'says-pc9', { hostID: 3, hostName: 'north-1' }],
  ['a host with no name', render, 'says-pc9', { hostID: 3, hostName: '' }],
  ['no host', render, 'new-pc', { hostID: 0, hostName: '' }],
  ['an open tag in a name', render, 'T&<box', { hostID: 0, hostName: '' }],
  ['markup in both names', render, 'T&<i>box</i>', { hostID: 3, hostName: bad }],
  ['a new seat', reason, 'new-seat', { conflictHosts: [] }],
  ['a conflict', reason, 'identity-conflict', { conflictHosts: [{ id: 1, name: 'a' }, { id: 2, name: 'b&<c' }] }],
].forEach(([what, column, value, row]) => {
  // As DataTables 2 reads a value: no tags, and a value with & is HTML.
  const box = win.document.createElement('div');
  box.innerHTML = column(value, 'filter', row).replace(/<[^>]*>/g, '');
  const found = box.textContent;
  check('a search finds the shown text: ' + what, [true, true], [found.includes(words(column(value, 'display', row))), found.includes(value)]);
});
check('the order of the rows stays: by the stored value', ['new-pc ', 'new-seat '],
  [render('new-pc', 'sort', { hostID: 0, hostName: '' }), reason('new-seat', 'sort', {})]);

$('#confirmApproveModal').trigger('click');
check('an approval sends the reviewed host and version of each ticked row',
  { pending: [7, 8], hosts: { 7: 3, 8: 0 }, versions: { 7: '7:abc', 8: '8:def' }, approvepending: 1 }, sent.data);

// ---- Select host: on for one row only, and it says why it is off.
const conflict = { id: 8, hostID: 0, reason: 'identity-conflict' };
const button = (list) => {
  ticked = list;
  onSelect(rows());
  // The table calls this after onSelect(). It sets the arrow of the menu.
  win.fogSyncActionBox({
    rows,
    table: () => ({ container: () => $('.dt-container')[0] }),
    page: { info: () => ({ recordsDisplay: 2 }) },
  });
  return ['#approve', '#selectHost', '#arrow'].map(id => ($(id).prop('disabled') ? 'off ' : 'on ') + ($(id).attr('title') || ''));
};
// "Approve selected" keeps its own rule: one or more ticked rows. The arrow
// says why, because the menu does not open when its one action is off.
check('no ticked row: off', ['off tick first', 'off tick first', 'off tick first'], button([]));
check('two rows: off, and why', ['on ', 'off one only', 'off one only'], button([conflict, { id: 9, hostID: 0, reason: 'identity-conflict' }]));
check('a row with a host: off, and why', ['on ', 'off has a host', 'off has a host'], button([{ id: 7, hostID: 3, reason: 'identity-conflict' }]));
check('another reason: off, and why', ['on ', 'off other reason', 'off other reason'], button([{ id: 7, hostID: 0, reason: 'no-mac' }]));
check('one conflict with no host: on, and the menu opens', ['on ', 'on ', 'on '], button([conflict]));
$('#approve').prop('disabled', true);
win.fogSyncActionBox({ rows, table: () => ({ container: () => $('.dt-container')[0] }), page: { info: () => ({ recordsDisplay: 2 }) } });
check('the menu opens when only Select host is possible', [true, false], [$('#approve').prop('disabled'), $('#arrow').prop('disabled')]);

// ---- the dialog.
const body = $('#selectHostBody');
const confirm = $('#confirmSelectHost');
const hosts = [
  { id: 1, name: bad, values: [
    { label: 'MAC Address', computer: 'aa', host: 'aa', result: 'match' },
    { label: 'System Serial', computer: bad, host: 'S1', result: 'differs' },
    { label: 'System UUID', computer: '', host: 'U1', result: 'unknown' },
  ] },
  { id: 3, name: 'north-2', pending: true, values: [] },
];
$('#selectHost').trigger('click');
check('it asks the server for this request', ['get', true], [sent.method, sent.action.endsWith('&sub=getPendingAgentHosts&enrollment=8')]);
answer(null, { computer: 'desk-7', text: 'Compare', selectable: true, hosts });
check('it shows the computer and the hosts', true, body.text().includes('desk-7') && body.text().includes('north-2'));
check('no text becomes markup', [0, bad], [body.find('img').length, body.find('.select-host label').first().text()]);
check('each value of the two, and the result', ['MAC Address', 'aa', 'aa', 'Matches', 'System Serial', bad, 'S1', 'Differs', 'System UUID', 'Not known', 'U1', 'Not known'],
  body.find('.select-host').first().find('tbody th, tbody td').toArray().map(el => el.textContent));
check('no host is selected in advance', [2, 0, true], [body.find('input').length, body.find('input:checked').length, confirm.prop('disabled')]);
check('only the pending host is marked', ['', 'A pending host'], body.find('.select-host').toArray().map(el => $(el).find('.pending-host').text()));
let before = calls;
confirm.prop('disabled', false).trigger('click');
check('with no host nothing is sent', before, calls);
body.find('input[value="3"]').prop('checked', true).trigger('change');
check('a selected host turns the approval on', false, confirm.prop('disabled'));
confirm.trigger('click');
check('the approval sends the selected host, and the hosts that were shown',
  { pending: [8], select: { 8: '3' }, compared: { 8: [1, 3] }, approvepending: 1 }, sent.data);
answer({}, { error: 'no' });
check('the list loads again after a refusal', 1, reloads);

$('#selectHost').trigger('click');
answer(null, { computer: 'desk-7', text: 'Correct the MACs', selectable: false, hosts });
check('hosts that cannot be selected have no button', [2, 0, true],
  [body.find('.select-host').length, body.find('input').length, confirm.prop('disabled')]);
$('#selectHost').trigger('click');
const late = answer;
$('#selectHost').trigger('click');
answer({}, { error: 'It failed' });
late(null, { computer: 'old', text: 'old', selectable: true, hosts });
check('an old answer is dropped, and an error shows', ['It failed', true], [body.text(), confirm.prop('disabled')]);
// The check of the person's sites answers before the page, with the reference
// in a field of its own (#4567). The page's own text has it already.
$('#selectHost').trigger('click');
answer({}, { error: 'It failed', code: 'server.internal', instance: 'urn:fog:request:0123abcd0123abcd0123abcd0123abcd' });
check('an internal failure shows its reference', 'It failed\nReference: 0123abcd0123abcd0123abcd0123abcd', body.text());
$('#selectHost').trigger('click');
answer({}, { error: 'It failed\nReference: 0123abcd0123abcd0123abcd0123abcd' });
check('a text with the reference shows it once', 'It failed\nReference: 0123abcd0123abcd0123abcd0123abcd', body.text());

// Allow Again submits the batch the dialog showed, with the version of each
// denial, and treats all request fields as text.
const denied = [
  { id: 11, hostname: bad, hostID: 0, decided: '2027-01-01', decisionVersion: '11:abc' },
  { id: 12, hostname: 'other', hostID: 4, hostName: 'FOG host', decisionVersion: '12:def' },
];
ticked = [];
onSelect(rows());
check('Allow Again is disabled without a selection', true, $('#allowAgain').prop('disabled'));
ticked = denied;
onSelect(rows());
check('Allow Again accepts multiple selected requests', false, $('#allowAgain').prop('disabled'));
before = calls;
$('#allowAgain').trigger('click');
check('the confirmation lists the selected requests as text', [2, 0, true],
  [$('#allowAgainRequests li').length, $('#allowAgainRequests img').length, $('#allowAgainRequests').text().includes(bad)]);
check('opening the confirmation does not submit', before, calls);
ticked = [ticked[1]];
$('#confirmAllowAgain').trigger('click');
check('the POST carries both reviewed versions', { pending: [11, 12], hosts: { 11: 0, 12: 4 },
  versions: { 11: '11:abc', 12: '12:def' }, allowagain: 1 }, sent.data);
answer(null, { msg: 'accepted' });
check('refresh after Allow Again', 2, reloads);
finish();
NODEEOF
