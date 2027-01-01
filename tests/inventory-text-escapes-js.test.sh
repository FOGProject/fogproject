#!/bin/bash
#
# A page shows the inventory text of a computer as text, never as markup
# (#4546).
#
# The inventory stores what a computer posts, such as a serial or a
# manufacturer of <img src=x onerror=...>. The audit page shows the old and the
# new value. The Firmware page and the hosts with no hardware model show the
# manufacturer and the model.
#
# Runs the real scripts of the pages in jsdom (tests/lib/fog-page.js). Only the
# table, the request and the dialog are made here.
#
# Usage: bash tests/inventory-text-escapes-js.test.sh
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

const bad = '"><img src=x onerror=alert(1)>';
// Runs one page script and checks each column that shows text of a computer.
// The table is the last one of the page, or the one with the given number.
const page = (body, script, row, fields, which) => {
  const win = open(body);
  const { $ } = win;
  const tables = [];
  $.fn.registerTable = (onSelect, options) => {
    tables.push(options.columns);
    return { row: () => ({ data: () => row }), on: () => {}, column: () => ({ search: () => ({ draw: () => {} }) }) };
  };
  $.fn.dataTable = { ext: { search: [] } };
  $.fn.modal = function() { return this; };
  $.getJSON = (url, done) => done({ changes: [
    { subjectLabel: bad, field: bad, oldValue: bad, newValue: bad },
  ] });
  win.Common = { node: 'x' };
  win.eval(fs.readFileSync('packages/web/management/js/fog/' + script, 'utf8'));
  const columns = tables[which === undefined ? tables.length - 1 : which];
  const div = win.document.createElement('div');
  fields.forEach(field => {
    div.innerHTML = columns.find(c => c.data === field).render(bad, 'display', row);
    check(script + ': the ' + field + ' column is text', [0, bad],
      [div.querySelectorAll('img').length, div.textContent]);
  });
  return win;
};

page('<div id="hardwaremodel-unassigned"></div>', 'hardwaremodel/fog.hardwaremodel.unassigned.js',
  { id: 1 }, ['name', 'sysman', 'sysproduct', 'sysversion', 'mbproductname']);
const firmware = '<form id="firmware-form"></form><table id="dataTable"></table><table id="firmware-hosts"></table>'
  + '<table id="firmware-by-host"></table><table id="firmware-update-history"></table>';
page(firmware, 'firmware/fog.firmware.list.js', { hostID: 1 },
  ['host', 'manufacturer', 'model', 'hardwareModel', 'device'], 1);
page(firmware, 'firmware/fog.firmware.list.js', { hostID: 1, devices: 2 },
  ['host', 'manufacturer', 'model', 'hardwareModel', 'biosVendor', 'biosVersion'], 2);
page(firmware, 'firmware/fog.firmware.list.js', { hostID: 1 },
  ['host', 'component', 'previousVersion', 'targetVersion', 'checkedVersion', 'reason']);

const row = { id: 1, affectedCount: 1 };
['createdTime', 'createdBy', 'ip', 'authSource', 'type', 'outcome', 'subjectLabel',
  'permission', 'correlationID', 'text'].forEach(name => { row[name] = bad; });
const { $ } = page('<table id="audit-table"><tbody><tr><td>row</td></tr></tbody></table>'
  + '<div id="audit-modal"><dl id="audit-detail"></dl><div id="audit-changes"></div></div>',
'audit/fog.audit.list.js', row, ['createdBy', 'type', 'permission', 'outcome', 'subjectLabel', 'ip']);
$('#audit-table tbody tr').trigger('click');
check('a change shows its subject, field and both values as text', [bad, bad, bad, bad],
  $('#audit-changes tbody td').toArray().map(td => td.textContent));
check('no value of the dialog is markup', [0, true],
  [$('#audit-modal img').length, $('#audit-detail').text().includes(bad)]);
finish();
NODEEOF
