#!/bin/bash
#
# The Pending Agents list shows the host in FOG that a request is bound to,
# as text and never as markup, and an approval sends the host each ticked row
# showed (#4507).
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

const win = open('<form id="agent-pending-form" method="post" action="?node=host&sub=pendingAgents">'
  + '<table id="dataTable"></table><button type="button" id="approve"></button>'
  + '<button type="button" id="confirmApproveModal"></button></form>');
const { $ } = win;
const ticked = [{ id: 7, hostID: 3 }, { id: 8, hostID: 0 }];
let options = null;
let sent = null;
$.fn.registerTable = (onSelect, opts) => {
  options = opts;
  return { rows: () => ({
    ids: () => ({ toArray: () => ticked.map(r => String(r.id)) }),
    data: () => ({ toArray: () => ticked }),
  }) };
};
$.apiCall = (method, action, data) => { sent = data; };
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
check('a row with no host shows the reported name only', ['new-pc', 0], [div.textContent, div.querySelectorAll('a').length]);
check('a search finds the host in FOG', true,
  render('says-pc9', 'filter', { hostID: 3, hostName: 'north-1' }).includes('north-1'));

$('#confirmApproveModal').trigger('click');
check('an approval sends the host of each ticked row',
  { pending: ['7', '8'], hosts: { 7: 3, 8: 0 }, approvepending: 1 }, sent);
finish();
NODEEOF
