#!/bin/bash
#
# The details arrow of a list row opens and closes the details, and never
# changes the selection. The rest of its cell selects the row (#4134).
#
# On a phone the cell with the arrow can be the only one, so the position of
# the click decides. In a list where a click selects no row, the whole cell is
# the control.
#
# This loads the whole fog.common.js in jsdom (tests/lib/fog-page.js), with the
# real DataTables, Responsive, Select and their style sheet, which draws the
# arrow. A column with the class "none" always folds, as the columns of a
# narrow list do. jsdom has no layout, so the test gives the positions: a cell
# of 301 px whose text starts 26 px from its edge.
#
# Usage: bash tests/details-control-does-not-select.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u
cd "$(dirname "$0")/.." || exit 1
if ! command -v node >/dev/null 2>&1; then
    [ -n "${CI:-}" ] && { echo "FAIL: node is not installed"; exit 1; }
    echo "SKIP: node is not installed"
    exit 0
fi

node <<'NODEEOF'
const { open, check, finish } = require('./tests/lib/fog-page.js');

const table = (id) => '<table id="' + id + '"></table>';
const win = open('<div class="card"><div class="tab-pane">' + table('list') + '</div></div>'
  + ['single', 'phone', 'rtl', 'bare', 'wide', 'off', 'none', 'api'].map(table).join(''), { tables: true });
const $ = win.$;
const left = 100;
const right = 401;
let start = 26;
const isRtl = (node) => !!$(node).closest('#rtl').length;
win.HTMLTableCellElement.prototype.getBoundingClientRect = () => ({ left, right });
win.Range.prototype.getClientRects = function() {
  const text = { width: 80 };
  if (isRtl(this.startContainer)) {
    text.right = right - start;
  } else {
    text.left = left + start;
  }
  return [{ left: 0, right: 0, width: 0 }, text];
};

const rows = [1, 2, 3].map((n) => ({
  id: 'r' + n, name: 'host' + n, mac: 'mac' + n, box: n, text: 'text' + n,
}));
const name = { data: 'name', title: 'Name', render: (d) => '<a href="#' + d + '">' + d + '</a> <i>up</i>' };
const mac = { data: 'mac', title: 'MAC' };
const box = { data: 'box', title: 'Box', render: () => '<input type="checkbox" class="associated">' };
const folded = { data: 'text', title: 'Text', className: 'none' };
const make = (id, columns, select = { style: 'multi+shift' }) => $('#' + id).DataTable({
  data: rows, columns, rowId: 'id', responsive: true, select, autoWidth: false,
});
const state = (dt) => ({
  open: dt.rows().indexes().toArray().filter((i) => dt.row(i).child.isShown()),
  selected: dt.rows({ selected: true }).indexes().toArray(),
});
// What a browser sends for a click or a tap, `from` px from the edge of the
// cell where its text starts.
const click = (node, from) => ['mousedown', 'mouseup', 'click'].forEach((type) => node.dispatchEvent(
  new win.MouseEvent(type, {
    bubbles: true, cancelable: true, clientX: isRtl(node) ? right - from : left + from,
  })
));
// The keyup of Enter. The browser itself makes the click on a focused link.
const enter = (node) => {
  const e = new win.KeyboardEvent('keyup', { bubbles: true, key: 'Enter', keyCode: 13 });
  node.dispatchEvent(e);
};
const cell = (dt, row, column) => dt.cell(row, column).node();
const nothing = { open: [], selected: [] };
let followed = [];
$(win.document).on('click', 'a', (e) => {
  if (!e.isDefaultPrevented()) {
    followed.push(e.currentTarget.getAttribute('href'));
  }
  e.preventDefault();
});

const lists = {
  'several columns, in a tab of a card': make('list', [name, mac, box, folded]),
  'one row to select, with a selector': make('single', [name, mac, box, folded],
    { style: 'single', selector: 'td:not(.fog-row-action)' }),
  'one visible column': make('phone', [name, folded]),
  'right to left': make('rtl', [name, folded]),
};
$('#rtl td').css('direction', 'rtl');
for (const [what, dt] of Object.entries(lists)) {
  const say = (does) => what + ': ' + does;
  const control = cell(dt, 0, 0);
  const link = control.querySelector('a');
  click(control, 12);
  check(say('a click on the arrow opens the details only'), { open: [0], selected: [] }, state(dt));
  click(control, 12);
  check(say('a second click closes them only'), nothing, state(dt));
  click(control, 150);
  check(say('a click on the rest of the cell selects the row only'), { open: [], selected: [0] }, state(dt));
  click(control, 12);
  check(say('the details of a selected row open, and it stays selected'), { open: [0], selected: [0] }, state(dt));
  click(control, 12);
  click(control.querySelector('i'), 150);
  check(say('a click on other content of the cell clears the selection'), nothing, state(dt));

  followed = [];
  click(link, 30);
  check(say('a click on the link follows it and opens no details'), [['#host1'], []], [followed, state(dt).open]);
  dt.rows().deselect();

  check(say('the Tab key reaches the cell'), '0', control.getAttribute('tabindex'));
  enter(control);
  check(say('Enter on the cell opens the details only'), { open: [0], selected: [] }, state(dt));
  enter(control);
  check(say('and closes them only'), nothing, state(dt));
  enter(link);
  check(say('Enter on the link leaves the details alone'), nothing, state(dt));
}

const phone = lists['one visible column'];
const control = cell(phone, 0, 0);
// The edges of the arrow's part.
for (const [text, from, opens] of [
  [26, 25, true], [26, 27, false], [40, 39, true], [40, 41, false], [10, 23, true], [10, 25, false],
]) {
  start = text;
  click(control, from);
  check('text at ' + text + ' px: a click at ' + from + ' px ' + (opens ? 'opens the details' : 'selects'),
    { open: opens ? [0] : [], selected: opens ? [] : [0] }, state(phone));
  click(control, from);
}
click(control.querySelector('a'), 12);
check('a link in the part of the arrow keeps its click', [], state(phone).open);

const list = lists['several columns, in a tab of a card'];
click(cell(list, 0, 1), 12);
check('a click on another cell selects the row', { open: [], selected: [0] }, state(list));
list.rows().deselect();
const tick = cell(list, 1, 2).querySelector('input');
click(tick, 12);
check('the checkbox of a row ticks and selects as before',
  [true, { open: [], selected: [1] }], [tick.checked, state(list)]);

const wide = make('wide', [name, mac]);
click(cell(wide, 0, 0), 12);
check('no folded column, so no arrow: the first cell selects', { open: [], selected: [0] }, state(wide));

win.document.head.insertAdjacentHTML('beforeend',
  '<style>table#bare > tbody > tr > td.dtr-control::before { display: none !important; }</style>');
const bare = make('bare', [name, folded]);
click(cell(bare, 0, 0), 12);
check('a hidden arrow: the first cell selects', { open: [], selected: [0] }, state(bare));

// `null` gives DataTables no select option at all.
for (const [id, select] of [['off', false], ['none', null], ['api', { style: 'api' }]]) {
  const dt = select === null
    ? $('#none').DataTable({ data: rows, columns: [name, folded], responsive: true, autoWidth: false })
    : make(id, [name, folded], select);
  const say = (does) => 'no selection by click (' + id + '): ' + does;
  const whole = cell(dt, 0, 0);
  click(whole, 150);
  check(say('a click on the rest of the cell opens the details'), { open: [0], selected: [] }, state(dt));
  click(whole, 12);
  check(say('a click on the arrow closes them'), nothing, state(dt));
  followed = [];
  click(whole.querySelector('a'), 30);
  check(say('a click on the link follows it and opens no details'), [['#host1'], []], [followed, state(dt).open]);
}

finish();
NODEEOF
