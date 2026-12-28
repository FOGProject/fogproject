#!/bin/bash
#
# The details control of a list row opens and closes the details, and never
# changes the selection (#4134).
#
# Select takes every click in a cell, and Responsive opens the details on a
# click in the same cell. So one click did both, and a row that the user only
# wanted to read could be deleted or tasked.
#
# This runs the real handler from fog.common.js on a real DOM (jsdom), with the
# real jQuery and the real DataTables, Responsive and Select. A column with the
# class "none" always folds, as the columns of a narrow list do.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node or jsdom missing the test FAILS if CI is set, and
# prints SKIP otherwise.
#
# Usage: bash tests/details-control-does-not-select.test.sh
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

const win = new JSDOM('<!doctype html><body><div class="card"><div class="tab-pane">'
  + '<table id="list"><thead><tr><th>Name</th><th>MAC</th><th>Box</th><th>Text</th></tr></thead></table>'
  + '</div></div><table id="single"><thead><tr><th>Name</th><th>MAC</th><th>Box</th><th>Text</th></tr></thead></table>'
  + '<table id="wide"><thead><tr><th>Name</th><th>MAC</th></tr></thead></table></body>', {
  runScripts: 'outside-only',
  pretendToBeVisual: true,
}).window;
win.eval(fs.readFileSync(js + 'jquery.min.js', 'utf8'));
win.eval(fs.readFileSync(js + 'datatables.min.js', 'utf8'));
// Absent before the fix: the checks below then fail by what the list does.
const control = src.match(/^function fogDetailsControl\(\) \{[\s\S]*?\n\}/m);
if (control && /^  fogDetailsControl\(\);$/m.test(src)) {
  win.eval('(' + control[0] + ')();');
}
const $ = win.$;

let failures = 0;
function check(name, want, got) {
  const ok = JSON.stringify(want) === JSON.stringify(got);
  failures += ok ? 0 : 1;
  console.log((ok ? 'ok: ' : 'FAIL: ') + name
    + (ok ? '' : ': want ' + JSON.stringify(want) + ', got ' + JSON.stringify(got)));
}
const rows = [1, 2, 3].map((n) => ({
  id: 'r' + n, name: 'host' + n, mac: 'mac' + n, box: n, text: 'text' + n,
}));
const columns = [
  { data: 'name' },
  { data: 'mac' },
  { data: 'box', render: () => '<input type="checkbox" class="associated">' },
  { data: 'text', className: 'none' },
];
const make = (id, select, cols) => $(id).DataTable({
  data: rows, columns: cols, rowId: 'id', responsive: true, select, autoWidth: false,
});
const state = (dt) => ({
  open: dt.rows().indexes().toArray().filter((i) => dt.row(i).child.isShown()),
  selected: dt.rows({ selected: true }).indexes().toArray(),
});
// What a browser sends for a click or a tap.
const click = (node) => ['mousedown', 'mouseup', 'click'].forEach((type) => node.dispatchEvent(
  new win.MouseEvent(type, { bubbles: true, cancelable: true })
));
const enter = (node) => {
  const e = $.Event('keyup');
  e.which = e.keyCode = 13;
  $(node).trigger(e);
};
const cell = (dt, row, column) => dt.cell(row, column).node();

for (const [name, id, select] of [
  ['a list in a tab of a card', '#list', { style: 'multi+shift' }],
  ['a list that selects one row, with a selector', '#single', { style: 'single', selector: 'td:not(.fog-row-action)' }],
]) {
  const dt = make(id, select, columns);
  const say = (what) => name + ': ' + what;
  const control = cell(dt, 0, 0);
  check(say('the columns fold, and the first cell is the control'), [true, true],
    [$(id).hasClass('collapsed'), control.classList.contains('dtr-control')]);
  click(control);
  check(say('a click opens the details only'), { open: [0], selected: [] }, state(dt));
  click(control);
  check(say('a second click closes them only'), { open: [], selected: [] }, state(dt));
  click(cell(dt, 0, 1));
  check(say('a click elsewhere selects the row'), { open: [], selected: [0] }, state(dt));
  click(control);
  check(say('opening the details of a selected row keeps it selected'), { open: [0], selected: [0] }, state(dt));
  click(control);
  check(say('and closing them too'), { open: [], selected: [0] }, state(dt));
  click(cell(dt, 0, 1));
  check(say('a click elsewhere clears the selection'), { open: [], selected: [] }, state(dt));
  check(say('the Tab key reaches the control'), '0', control.getAttribute('tabindex'));
  enter(control);
  check(say('Enter opens the details only'), { open: [0], selected: [] }, state(dt));
  enter(control);
  check(say('and closes them only'), { open: [], selected: [] }, state(dt));
  const box = cell(dt, 1, 2).querySelector('input');
  click(box);
  check(say('the checkbox of a row ticks and selects as before'),
    [true, { open: [], selected: [1] }], [box.checked, state(dt)]);
}

// Nothing folds: the first cell keeps the class but is no control.
const wide = make('#wide', { style: 'multi+shift' }, columns.slice(0, 2));
click(cell(wide, 0, 0));
check('a list with no folded column: a click on the first cell selects the row',
  [true, { open: [], selected: [0] }],
  [cell(wide, 0, 0).classList.contains('dtr-control'), state(wide)]);

process.exit(failures ? 1 : 0);
NODEEOF
