#!/bin/bash
#
# The Release Reservation button of the temporary firmware hosts (#3146).
#
#   tests/firmware-maintenance-release.test.sh
#
# The button was the submit of a form. disableFormDefaults() in fog.common.js
# stops the submit of every form, so it sent nothing. This runs the page's
# script against a small stand-in for jQuery: a click opens the dialog and
# sends nothing, the confirm sends one POST with the host ID through
# $.apiCall(), and the list is read again after the answer. The old DataTable
# is destroyed before its HTML goes, and the new list starts after it.
# tests/server-list-tables.test.sh runs the same with the real DataTables.
#
# Needs node. Skips rather than failing when it is absent, the same as the
# other node-driven tests here.
#
# Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SCRIPT="$HERE/../packages/web/management/js/fog/host/fog.host.firmwareMaintenance.js"

[[ -f $SCRIPT ]] || { echo "FAIL: $SCRIPT not found"; exit 1; }

command -v node >/dev/null 2>&1 || {
    echo "SKIP: node is not installed"
    exit 0
}

node_out=$(SCRIPT="$SCRIPT" node <<'NODEEOF' 2>&1
const src = require('fs').readFileSync(process.env.SCRIPT, 'utf8');
const check = (name, ok) => console.log((ok ? 'PASS: ' : 'FAIL: ') + name);

const handlers = {}, props = {}, calls = [], gets = [], steps = [];
const oldTable = {
  0: {}, length: 1,
  DataTable: () => ({ready: () => true, destroy: () => { steps.push('destroy'); }})
};
let shown = 0, hidden = 0, mac = '', listHtml = 'old';
const rowButton = {data: {id: 42, mac: '02:00:00:00:02:09'}};
function $(sel) {
  if (sel === rowButton) {
    return {data: (k) => rowButton.data[k]};
  }
  if (sel === '<div>') {
    // The fetched page: only the list element is taken from it.
    let nodes;
    const div = {
      append: (n) => { nodes = n; return div; },
      find: (s) => ({html: () => s === '#maintenanceHosts' ? 'list of ' + nodes : undefined})
    };
    return div;
  }
  return {
    0: sel,
    find: () => oldTable,
    on: (event, child, fn) => { handlers[sel + (fn ? ' ' + child : '')] = fn || child; },
    prop: (k, v) => { props[sel] = v; },
    text: (v) => { if (sel === '#maintenanceReleaseMac') mac = v; },
    html: (v) => { if (sel === '#maintenanceHosts') { listHtml = v; steps.push('html'); } },
    modal: (what) => { if (sel === '#maintenanceReleaseModal' && what === 'show') shown++; }
  };
}
$.fn = {dataTable: {isDataTable: () => true}};
$.hideModal = () => { hidden++; };
$.parseHTML = (html) => html;
$.apiCall = (method, url, data, cb) => { calls.push({method, url, data, cb}); };
$.ajax = (url, opts) => ({done: (fn) => { gets.push({url, opts}); fn('page' + gets.length); }});
new Function('jQuery', 'document', 'fogStartLists', src)($, {body: {contains: () => true}},
  (root) => { steps.push('start ' + root[0]); });

const click = handlers['#maintenanceHosts .maintenance-release'];
const confirm = handlers['#confirmMaintenanceRelease'];
check('the row button and the confirm button have a handler', !!click && !!confirm);
if (click && confirm) {
  click.call(rowButton);
  check('a click opens the dialog with the MAC and sends nothing',
    shown === 1 && mac === rowButton.data.mac && calls.length === 0);
  confirm();
  check('the confirm sends one POST with the host ID', calls.length === 1
    && calls[0].method === 'post' && /node=host&sub=firmwareMaintenance$/.test(calls[0].url)
    && calls[0].data.maintenanceHostID === 42);
  check('the confirm button is off while the request runs', props['#confirmMaintenanceRelease'] === true
    && gets.length === 0);
  calls[0].cb(null, {msg: 'x'});
  check('after a success the dialog closes and the list is read again', hidden === 1
    && gets.length === 1 && gets[0].opts.data.contentOnly === true && listHtml === 'list of page1'
    && props['#confirmMaintenanceRelease'] === true);
  check('the old table goes first, and the new list starts last',
    steps.join() === 'destroy,html,start #maintenanceHosts');
  click.call(rowButton);
  check('the next click on a row turns the confirm button on', props['#confirmMaintenanceRelease'] === false);
  confirm();
  calls[1].cb({status: 404}, {error: 'x'});
  check('after a refusal the list is read again too', hidden === 2 && listHtml === 'list of page2');
}
NODEEOF
)
echo "$node_out"
[[ $(grep -c '^PASS' <<<"$node_out") -eq 8 ]] && ! grep '^FAIL' <<<"$node_out" >/dev/null
