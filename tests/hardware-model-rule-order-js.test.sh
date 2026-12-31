#!/bin/sh
# The Rule order page (#3829): a row moves by drag and by each of its four
# buttons, a button keeps the focus so the keyboard can press it again, and
# Save order posts the id of every rule in the order on the page.
#
# The shipped page script runs in node on a jQuery stand-in and a small grid
# that draws the cells the script renders. The keyboard needs no code of its
# own: Enter and Space click a <button>, so the test checks that the controls
# are real buttons with a name, and where the focus is after a press.
#
# Usage: sh tests/hardware-model-rule-order-js.test.sh
# Exit status 0 = pass or skip, 1 = fail.
if ! command -v node >/dev/null 2>&1; then
    echo "SKIP hardware model rule order: node is not installed"
    exit 0
fi
cd "$(dirname "$0")/.." || exit 1
node - <<'JS'
const fs = require('fs');
const script = fs.readFileSync(
    'packages/web/management/js/fog/hardwaremodel/fog.hardwaremodel.ruleorder.js',
    'utf8'
);
let fail = 0;
const same = (what, want, got) => {
    const ok = JSON.stringify(want) === JSON.stringify(got);
    fail += ok ? 0 : 1;
    console.log((ok ? 'ok: ' : 'FAIL: ') + what
        + (ok ? '' : ': want ' + JSON.stringify(want) + ', got ' + JSON.stringify(got)));
};
const TEXTS = {
    drag: 'Drag', top: 'To the top', up: 'Up', down: 'Down', bottom: 'To the bottom',
    moved: 'Position {0} of {1}', empty: 'None',
};
const TABLE = '#hardwaremodel-order-table', SAVE = '#hardwaremodel-order-save', STATUS = '#hardwaremodel-order-status';

// One page with rules 1 to `count`. `refusal` is what the server answers.
const page = (count, { maySave = true, refusal = null } = {}) => {
    const rows = Array.from({ length: count }, (_, i) => ({
        id: i + 1, position: i + 1, model: 'M' + (i + 1), manufacturer: 'LENOVO',
        text: 'System product: Equals <P' + (i + 1) + '> AND Asset tag: Equals <A>',
    }));
    const els = {
        [TABLE]: { data: { rows, texts: TEXTS }, on: {} },
        [SAVE]: maySave ? { on: {}, props: {} } : null,
        [STATUS]: maySave ? { on: {}, text: '' } : null,
    };
    const posts = [], shown = [];
    let options, grid = [], focused = null, onReorder = null;
    // The grid shows the rows by position, as orderFixed asks for.
    const draw = () => { grid = [...rows].sort((a, b) => a.position - b.position); };
    const rowApi = row => ({ data: () => row, node: () => ({ row }) });
    const dt = {
        rows: () => ({ invalidate: () => ({ draw }) }),
        row: tr => rowApi(tr.row),
        on: (name, fn) => { if (name === 'row-reorder') { onReorder = fn; } return dt; },
    };
    const wrap = e => {
        const set = {
            length: e ? 1 : 0,
            data: name => e ? e.data[name] : undefined,
            text: v => { if (e) { e.text = v; } return set; },
            prop: (name, v) => { if (e) { e.props[name] = v; } return set; },
            attr: name => e.attrs[name],
            closest: () => e.tr,
            // On a row: the button that a selector names.
            find: sel => ({
                trigger: name => { focused = name === 'focus' ? [e.row.id, sel.match(/data-move="(\w+)"/)[1]] : null; },
            }),
            on: (name, child, fn) => {
                if (e) { e.on[name] = fn || child; }
                return set;
            },
            DataTable: o => { options = o; draw(); return dt; },
        };
        return set;
    };
    const $ = arg => typeof arg === 'function' ? arg() : wrap(typeof arg === 'string' ? els[arg] : arg);
    $.inArray = (v, list) => list.indexOf(v);
    $.each = (list, fn) => { for (const k of Object.keys(list)) { if (fn(Array.isArray(list) ? +k : k, list[k]) === false) { break; } } };
    $.map = (list, fn) => list.map(fn);
    $.escapeHtml = s => String(s).replace(/</g, '&lt;').replace(/>/g, '&gt;');
    $.apiCall = (method, url, body, cb) => {
        posts.push({ method, url, ids: body.ids, off: els[SAVE].props.disabled });
        // As fog.common.js: the words of the server go on the page.
        shown.push(refusal ? refusal.error : 'saved');
        cb(refusal ? { status: 409 } : null);
    };
    new Function('$', 'Common', script)($, { node: 'hardwaremodel' });
    const cell = (row, i) => options.columns[i].render(row[options.columns[i].data], 'display');
    return {
        posts, shown,
        options: () => options,
        list: () => grid.map(r => r.id).join(' '),
        positions: () => grid.map(r => r.position).join(' '),
        // Presses a button of a rule, as a click or as Enter and Space do.
        press: (id, move) => {
            focused = null;
            const row = rows.find(r => r.id === id);
            els[TABLE].on.click.call({ attrs: { 'data-move': move }, tr: { row } });
        },
        focused: () => focused,
        status: () => els[STATUS].text,
        // Drags a rule to a place. RowReorder names every row that shifts.
        drag: (id, to) => {
            const from = grid.findIndex(r => r.id === id), dragged = grid[from], left = grid.filter(r => r.id !== id);
            left.splice(to, 0, dragged);
            const node = new Map(grid.map(r => [r, { id: r.id }]));
            const diff = left.map((r, i) => ({ node: node.get(r), newPosition: i, oldPosition: grid.indexOf(r) }))
                .filter(d => d.newPosition !== d.oldPosition);
            onReorder({}, diff, { triggerRow: { data: () => dragged, node: () => node.get(dragged) } });
        },
        save: () => els[SAVE].on.click({ preventDefault() {} }),
        saveOff: () => els[SAVE].props.disabled,
        moveCell: () => cell(rows[0], 0),
        conditions: () => cell(rows[0], options.columns.length - 1),
        bound: () => [!!onReorder, !!els[TABLE].on.click],
    };
};

// --- the buttons ---
let p = page(5);
same('the list opens in the order of the server', '1 2 3 4 5', p.list());
p.press(3, 'up');
same('Up moves one place', '1 3 2 4 5', p.list());
same('the status names the new place', 'Position 2 of 5', p.status());
p.press(3, 'down');
same('Down moves it back', '1 2 3 4 5', p.list());
p.press(4, 'top');
same('To the top', '4 1 2 3 5', p.list());
p.press(1, 'bottom');
same('To the bottom', '4 2 3 5 1', p.list());
same('the positions count from 1 after each move', '1 2 3 4 5', p.positions());
for (const [id, move] of [[4, 'up'], [4, 'top'], [1, 'down'], [1, 'bottom']]) {
    p.press(id, move);
    same(move + ' at that end moves nothing', ['4 2 3 5 1', null], [p.list(), p.focused()]);
}

// --- the keyboard ---
p = page(4);
p.press(1, 'down');
same('the same button of the same rule has the focus', [1, 'down'], p.focused());
p.press(...p.focused());
same('so a second press moves the same rule again', ['2 3 1 4', [1, 'down']], [p.list(), p.focused()]);
const buttons = p.moveCell().match(/<button type="button"[^>]*>/g) || [];
same(
    'each control is a button with a name',
    ['To the top', 'Up', 'Down', 'To the bottom'],
    buttons.map(b => (b.match(/ aria-label="([^"]+)"/) || [])[1])
);

// --- drag ---
p = page(5);
p.drag(1, 3);
same('drag down', '2 3 4 1 5', p.list());
p.drag(5, 0);
same('drag up', '5 2 3 4 1', p.list());
same('the positions count from 1 after a drag', '1 2 3 4 5', p.positions());
p.press(4, 'up');
same('a button works after a drag', '5 2 4 3 1', p.list());
const drag = p.options().rowReorder;
same('a mousedown on a button or its icon starts no drag', 'button, button *', drag.excludedChildren);
same('the grid does not write the drop itself', false, drag.update);

// --- save ---
p.save();
same(
    'Save order posts every id, first to last, in one field',
    [{ method: 'post', url: '../management/index.php?node=hardwaremodel&sub=saveruleorder', ids: '5,2,4,3,1', off: true }],
    p.posts
);
same('the button works again after the answer', false, p.saveOff());
p = page(3, { refusal: { error: 'Somebody added or removed a rule' } });
p.press(3, 'top');
p.save();
same(
    'a 409 shows the words of the server, keeps the order, and gives the button back',
    [['Somebody added or removed a rule'], '3 1 2', false],
    [p.shown, p.list(), p.saveOff()]
);

// --- the whole list on one page ---
p = page(60);
const o = p.options();
same('no paging, no search', [false, false], [o.paging, o.searching]);
same('no column sorts', true, o.columnDefs.some(d => d.targets === '_all' && d.orderable === false));
p.save();
same('a long list posts every id', 60, p.posts[0].ids.split(',').length);
same('one row has all conditions of its rule, as text and not markup',
    'System product: Equals &lt;P1&gt; AND Asset tag: Equals &lt;A&gt;', p.conditions());

// --- a user who may not save ---
p = page(3, { maySave: false });
same('a viewer sees the list', '1 2 3', p.list());
same('and has no drag, no button and no Move column', [false, false, false, 4],
    [p.options().rowReorder, ...p.bound(), p.options().columns.length]);

// --- no rules ---
p = page(0);
p.save();
same('an empty list opens and saves', ['', ''], [p.list(), p.posts[0].ids]);

console.log(fail ? fail + ' check(s) failed' : 'all checks passed');
process.exit(fail ? 1 : 0);
JS
