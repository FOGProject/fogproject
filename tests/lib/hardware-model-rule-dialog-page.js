'use strict';
// The page half of tests/hardware-model-rule-dialog-page-db.test.php: the
// markup and the grid rows of the real page, in jsdom, with jQuery,
// fog.common.js and the page scripts, driven by real events. Only the grid,
// Bootstrap's modal and the wire are stand-ins.
//
//   node hardware-model-rule-dialog-page.js sent.json repo-root
//
// The line "POSTS {json}" gives the posts that the PHP half sends on.
const fs = require('fs');
const [file, repo] = process.argv.slice(2);
const jsdom = require('./find-jsdom.js')(repo);
if (!jsdom) {
    console.log((process.env.CI ? 'FAIL' : 'SKIP') + ': jsdom is not installed');
    process.exit(process.env.CI ? 1 : 0);
}
const sent = JSON.parse(fs.readFileSync(file, 'utf8'));
const read = name => fs.readFileSync(repo + '/packages/web/management/js/' + name, 'utf8');
let failed = 0;
const same = (name, want, got) => {
    const ok = JSON.stringify(want) === JSON.stringify(got);
    failed += ok ? 0 : 1;
    console.log((ok ? 'PASS: ' : 'FAIL: ') + name
        + (ok ? '' : ': want ' + JSON.stringify(want) + ', got ' + JSON.stringify(got)));
};

// One page. `prefix` is the prefix of the rule form, `rows` fill its grid.
const page = (html, script, prefix, grid, rows) => {
    const w = new jsdom.JSDOM('<!doctype html><body></body>', {
        runScripts: 'outside-only', pretendToBeVisual: true, virtualConsole: new jsdom.VirtualConsole(),
        url: 'http://localhost/fog/management/index.php',
    }).window;
    w.eval(read('jquery.min.js'));
    w.Pace = { track: fn => fn(), ignore: fn => fn() };
    w.Common = { node: 'hardwaremodel', id: 1 };
    w.bootbox = {};
    w.eval(read('fog/fog.common.js'));
    w.document.body.innerHTML = html;
    const $ = w.jQuery, doc = w.document, posts = [], notes = [], columns = {};
    let selected = [], onSelect = null;
    $.fn.registerTable = function (select, options) {
        const id = this.attr('id'), on = [];
        columns[id] = options.columns;
        const api = {
            on: (names, fn) => { on.push(fn); return api; },
            rows: () => ({ count: () => selected.length, data: () => selected }),
            ajax: { reload: () => {} },
        };
        if (id === grid) {
            onSelect = () => { if (select) { select(api.rows()); } on.forEach(fn => fn()); };
        }
        return api;
    };
    // jQuery calls a ready handler later; the page is drawn already.
    $.fn.ready = function (fn) { fn($); return this; };
    // Nothing in a hidden dialog takes the focus.
    $.fn.modal = function () { return this.css('display', 'block'); };
    $.hideModal = modal => modal.css('display', 'none');
    $.registerGeneralTab = () => {};
    $.notify = (title, body) => notes.push(body);
    $.apiCall = (method, url, body, cb) => { posts.push({ url: url, body: body }); cb(null); };
    w.eval(read('fog/hardwaremodel/' + script));

    const box = doc.getElementById(prefix + '-conditions');
    const field = (i, name) => box.children[i].querySelector('[data-field="' + name + '"]');
    const each = fn => Array.from(box.children).map(fn);
    const hidden = attr => each(line => line.querySelector('[' + attr + ']').classList.contains('d-none'));
    const add = doc.getElementById(prefix + '-condition-add');
    return {
        posts: posts, notes: notes,
        pick: id => { selected = rows.filter(row => row.id === id); onSelect(); },
        click: id => doc.getElementById(id).click(),
        add: () => add.click(),
        addOff: () => add.disabled,
        remove: i => box.children[i].querySelector('[data-remove]').click(),
        removeOff: () => each(line => line.querySelector('[data-remove]').disabled),
        and: () => hidden('data-and').map(off => !off),
        warns: () => hidden('data-placeholder').map(off => !off),
        lines: () => each((line, i) => ['source', 'mode', 'pattern'].map(name => field(i, name).value)),
        set: (i, name, value) => {
            const el = field(i, name);
            el.value = value;
            el.dispatchEvent(new w.Event(name === 'pattern' ? 'input' : 'change', { bubbles: true }));
        },
        value: (id, v) => { doc.getElementById(id).value = v; },
        focused: () => doc.activeElement === add ? 'add'
            : each((line, i) => doc.activeElement === field(i, 'source') ? i : -1).filter(i => i >= 0)[0],
        cell: row => {
            const col = columns[grid].filter(c => c.data === 'text')[0];
            return col.render(row.text, 'display', row);
        },
        // The ids that a click on a label or a screen reader needs once.
        doubled: () => {
            const ids = Array.from(doc.querySelectorAll('[id]')).map(el => el.id);
            return ids.filter((id, i) => ids.indexOf(id) !== i);
        },
    };
};
const EDIT = 'hardwaremodel-rule-edit', ADD = 'hardwaremodel-rule-add', COMMIT = 'hardwaremodel-rule-commit';
const tab = () => page(sent.rules, 'fog.hardwaremodel.edit.js', 'hwm-rule', 'hardwaremodel-rules-table', sent.ruleRows);
const THREE = [['sysproduct', 'exact', '<B>7090</B>'], ['sysversion', 'contains', 'GEN 3'], ['caseasset', 'prefix', 'SALE']];

// ----- The grid.
let p = tab();
const row = sent.ruleRows.filter(r => r.id === sent.ids.three)[0];
same('one row has every condition, joined by AND, and no markup of a pattern',
    'System product: Equals &quot;&lt;B&gt;7090&lt;/B&gt;&quot; AND System version: Contains &quot;GEN 3&quot; AND '
    + 'Asset tag: Starts with &quot;SALE&quot;', p.cell(row).replace(/"/g, '&quot;'));

// ----- Edit a rule with three conditions.
p.pick(sent.ids.three);
p.click(EDIT);
same('Edit draws a line for each condition', THREE, p.lines());
same('AND is above each line but the first', [false, true, true], p.and());
same('each line can go', [false, false, false], p.removeOff());
p.remove(1);
same('Remove takes its own line', [THREE[0], THREE[2]], p.lines());
same('and the focus goes to Add condition', 'add', p.focused());
p.click(COMMIT);
const edit = p.posts[0].body;
same('the post has the first condition in the three fields', THREE[0], [edit.source, edit.mode, edit.pattern]);
same('and the others as JSON', [{ source: 'caseasset', mode: 'prefix', pattern: 'SALE' }], JSON.parse(edit.conditions));
same('for the rule that was selected', sent.ids.three, edit.ruleID);
p.click(EDIT);
p.remove(0);
same('without its first line, the next one is the first', [[false, true], THREE[1]], [p.and(), p.lines()[0]]);
p.remove(0);
same('the last line has no remove', [[THREE[2]], [true]], [p.lines(), p.removeOff()]);
p.remove(0);
same('and a click on it takes nothing', [THREE[2]], p.lines());
p.click(COMMIT);
same('one line posts an empty list, so the server drops the others', '[]', p.posts[1].body.conditions);
p.click(EDIT);
same('a dialog that opens again has the row, not what was typed', THREE, p.lines());

// ----- Add conditions, up to five.
p.click(ADD);
same('Add rule has one empty line', [['sysproduct', 'exact', '']], p.lines());
p.add();
same('a new line takes a source that no line has', [2, 'sysversion', 'exact', ''], [p.lines().length].concat(p.lines()[1]));
same('and has the focus', 1, p.focused());
p.set(1, 'source', 'caseasset');
p.add();
same('again a free source', 'sysversion', p.lines()[2][0]);
p.add();
same('four lines: a fifth is allowed', false, p.addOff());
p.add();
same('five lines, each on its own source', [5, 5], [p.lines().length, new Set(p.lines().map(l => l[0])).size]);
same('five lines: no more', true, p.addOff());
p.add();
same('and a click adds nothing', 5, p.lines().length);
p.remove(4);
same('four again: Add condition is back', false, p.addOff());
p.click(ADD);
p.set(0, 'mode', 'suffix');
p.pick(sent.ids.three);
p.click(EDIT);
p.click(ADD);
same('Add rule after an edit has what the last Add had chosen, in one line', [['sysproduct', 'suffix', '']], p.lines());

// ----- The warning on a value of the firmware, for each line.
p.pick(sent.ids.one);
p.click(EDIT);
same('a loaded firmware value warns', [true], p.warns());
p.add();
p.set(1, 'source', 'caseasset');
same('the new line has no value and no warning', [true, false], p.warns());
p.set(1, 'pattern', '  n/a ');
same('a typed one warns on its own line, in any case', [true, true], p.warns());
p.set(0, 'pattern', 'N/A 1');
same('and the other line stops', [false, true], p.warns());
p.set(1, 'source', 'sysversion');
same('a source that is no serial number or asset tag does not warn', [false, false], p.warns());
same('on the Rules tab a source change keeps the pattern', '  n/a ', p.lines()[1][2]);

// ----- A list that FOG cannot read.
p.pick(sent.ids.broken);
p.click(EDIT);
same('it shows as an empty second condition', [['sysproduct', 'exact', 'BROKEN'], ''], [p.lines()[0], p.lines()[1][2]]);
p.click(COMMIT);
const broken = p.posts[p.posts.length - 1].body;

// ----- Create rule from a host with no model.
const u = page(sent.unassigned, 'fog.hardwaremodel.unassigned.js', 'hwm-new', 'hardwaremodel-unassigned-table', sent.hostRows);
u.pick(5);
u.click('hardwaremodel-create-rule');
same('Create rule starts with the system product of the host', [['sysproduct', 'exact', '21AB']], u.lines());
u.add();
same('a new condition has the value of the host', ['sysversion', 'exact', 'ThinkPad X1'], u.lines()[1]);
u.set(1, 'source', 'sysserial');
same('the pattern follows the source, and warns', ['N/A', [false, true]], [u.lines()[1][2], u.warns()]);
u.set(1, 'source', 'caseasset');
same('and follows again', ['SALE0005', [false, false]], [u.lines()[1][2], u.warns()]);
u.set(1, 'mode', 'prefix');
u.set(1, 'pattern', 'SALE');
u.add();
same('another line leaves the typed pattern', ['caseasset', 'prefix', 'SALE'], u.lines()[1]);
u.remove(2);
u.click('hardwaremodel-unassigned-commit');
same('no model chosen: no post', 0, u.posts.length);
u.value('hwm-new-model', '1');
u.click('hardwaremodel-unassigned-commit');
const create = u.posts[0].body;
same('the post has the model, the manufacturer of the host and both conditions',
    ['1', '1', 'sysproduct', 'exact', '21AB', [{ source: 'caseasset', mode: 'prefix', pattern: 'SALE' }]],
    [create.modelID, create.manufacturerID, create.source, create.mode, create.pattern, JSON.parse(create.conditions)]);
u.click('hardwaremodel-create-rule');
same('Create rule again starts over', [['sysproduct', 'exact', '21AB']], u.lines());
same('no id is on the page twice', [[], []], [p.doubled(), u.doubled()]);

console.log('POSTS ' + JSON.stringify({ edit: edit, broken: broken, create: create }));
process.exit(failed ? 1 : 0);
