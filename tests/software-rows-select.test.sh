#!/bin/bash
#
# A click on a row of the Software tab selects it, and Remove selected asks
# about the selected rows (#4349). The Action, the arrows and Undo do their own
# work, and a row that is not a link of this page cannot be selected.
#
# This runs the real fog.common.js in jsdom (tests/lib/fog-page.js) with the
# real DataTables. The server is made here.
#
# Usage: bash tests/software-rows-select.test.sh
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

const page = (canEdit) => {
  const head = ['#', 'Software', 'Package', 'Backend', 'Action'].map((text) => '<th>' + text + '</th>').join('');
  const win = open('<div id="s-i18n" data-remove-text="{name}?"></div>'
    + '<table id="s-grid" data-can-edit="' + canEdit + '"><thead><tr>' + head + '</tr></thead><tbody></tbody></table>'
    + '<button id="s-remove-selected" disabled></button><p id="s-remove-text"></p>'
    + '<button id="s-remove-stop"></button><button id="s-remove-uninstall"></button>', { tables: true });
  const $ = win.$;
  const row = (id, linked) => ({ id, name: 'p' + id, package: 'k', backend: 'b', state: '', linked, note: linked ? '' : 'disabled' });
  $.ajax = (options) => options.success({ data: [row(1, true), row(2, true), row(3, true), row(4, false)], available: [] });
  $.fn.modal = function() { return this; };
  $.hideModal = () => {};
  $.registerCreateAndAssociate = () => {};
  $.registerSoftwareGrid({ slug: 's', node: 'group', id: 1 });
  const rows = () => $('#s-grid tbody tr').toArray();
  return {
    $, win, rows,
    click: (at, what, init = {}) => $(rows()[at]).find(what)[0]
      .dispatchEvent(new win.MouseEvent('click', { bubbles: true, cancelable: true, ...init })),
    selected: () => rows().filter((tr) => $(tr).hasClass('selected')).map((tr) => $(tr).find('td').eq(1).text().slice(0, 2)),
    off: () => $('#s-remove-selected').prop('disabled')
  };
};

let p = page(1);
// RowReorder takes the mouse press of its handle and lays a copy of the row over
// it, so the row gets no click. Only the grip icon may do that.
const drags = (what) => {
  const at = p.$(p.rows()[0]).find(what)[0];
  const send = (type, to) => to.dispatchEvent(new p.win.MouseEvent(type, { bubbles: true, cancelable: true, button: 0 }));
  send('mousedown', at);
  const found = p.$('.dt-rowReorder-float').length;
  send('mouseup', p.win.document.body);
  return found;
};
check('a press on the first cell, its number or an arrow starts no drag', [0, 0, 0], ['td:eq(0)', '.sw-num', '.sw-down i'].map(drags));
check('a press on the grip icon does', 1, drags('.fa-grip-vertical'));
p = page(1);
check('no row has a checkbox, and nothing is selected', [0, [], true], [p.$('#s-grid input').length, p.selected(), p.off()]);
for (let cell = 0; cell < 5; cell++) {
  p.click(0, 'td:eq(' + cell + ')');
  check('a click on cell ' + cell + ' selects the row', [['p1'], false], [p.selected(), p.off()]);
  p.click(0, 'td:eq(' + cell + ')');
  check('and a second click clears it', [[], true], [p.selected(), p.off()]);
}
p.click(1, 'select.sw-action');
check('a click on the Action selects nothing', [], p.selected());
p.click(1, '.sw-up i');
check('nor does an arrow, which moves the row', [[], 'p2'], [p.selected(), p.$(p.rows()[0]).find('td').eq(1).text()]);
p.click(3, 'td:eq(1)');
check('a row that is not linked here cannot be selected', [[], true], [p.selected(), p.off()]);
p.click(1, 'td:eq(1)');
p.click(3, 'td:eq(1)', { shiftKey: true });
check('also not between two clicks with Shift', false, p.selected().includes('p4'));
p = page(1);
p.click(0, 'td:eq(1)');
p.click(2, 'td:eq(1)');
p.$(p.rows()[0]).find('select').val('present').trigger('change');
check('an edit keeps the selection', ['p1', 'p3'], p.selected());
p.$('#s-remove-selected').trigger('click');
check('Remove selected asks about the selected rows', 'p1, p3?', p.$('#s-remove-text').text());
p.$('#s-remove-stop').trigger('click');
check('the answer marks them, and clears the selection', [2, [], true], [p.$('.sw-undo').length, p.selected(), p.off()]);
p.click(0, 'td:eq(2)');
check('a marked row cannot be selected', [], p.selected());
p.click(0, '.sw-undo');
p.click(0, 'td:eq(2)');
check('after Undo it can', ['p1'], p.selected());
p = page(0);
p.click(0, 'td:eq(1)');
check('view only: a click selects nothing', [], p.selected());
finish();
NODEEOF
