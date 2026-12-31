#!/bin/sh
# The Rules tab of a hardware model (#3827): Edit selected follows the
# selection, the rule dialog holds the values of the row, Add rule after an
# edit opens as before, and the rules run only when the box or the button asks.
#
# The shipped page scripts and the shipped $.registerApplyRules run in node on
# a jQuery stand-in with real fields and a small grid. The conditions of the
# rule are a plain list here: tests/hardware-model-rule-dialog-page-db.test.php
# runs $.registerRuleConditions on the markup of the page.
#
# Usage: sh tests/hardware-model-rule-dialog-js.test.sh
# Exit status 0 = pass or skip, 1 = fail.
if ! command -v node >/dev/null 2>&1; then
    echo "SKIP hardware model rule dialog: node is not installed"
    exit 0
fi
cd "$(dirname "$0")/.." || exit 1
node - <<'JS'
const fs = require('fs');
const dir = 'packages/web/management/js/fog/';
const common = fs.readFileSync(dir + 'fog.common.js', 'utf8');
const lift = name => {
    const from = common.indexOf('\n$.' + name + ' = function(');
    if (from < 0) {
        console.log('FAIL: $.' + name + ' is not in fog.common.js');
        process.exit(1);
    }
    return common.slice(from, common.indexOf('\n};\n', from) + 4);
};
const helpers = lift('registerApplyRules');
let fail = 0;
const same = (what, want, got) => {
    const ok = JSON.stringify(want) === JSON.stringify(got);
    fail += ok ? 0 : 1;
    console.log((ok ? 'ok: ' : 'FAIL: ') + what
        + (ok ? '' : ': want ' + JSON.stringify(want) + ', got ' + JSON.stringify(got)));
};

const ROWS = [
    {
        id: 11, manufacturerID: 3, manufacturer: 'LENOVO', text: '',
        conditions: [
            { source: 'sysversion', mode: 'prefix', pattern: 'THINK' }, { source: 'caseasset', mode: 'prefix', pattern: 'SALE' },
        ],
    },
    {
        id: 12, manufacturerID: null, manufacturer: 'Any manufacturer', text: '',
        conditions: [{ source: 'sysserial', mode: 'exact', pattern: 'N/A' }],
    },
];
const MAKER = '#hwm-rule-manufacturer';
// The conditions as [source, mode, pattern] each.
const flat = list => list.map(c => [c.source, c.mode, c.pattern]);

// A grid: the rows, which of them are selected, and the events the script binds.
const makeGrid = () => {
    const on = {};
    const grid = {
        selected: [],
        reloads: 0,
        fire: name => (on[name] || []).forEach(fn => fn()),
        select: ids => { grid.selected = ids; grid.fire('select'); },
        api: {
            on: (names, fn) => { names.split(' ').forEach(n => (on[n] = on[n] || []).push(fn)); return grid.api; },
            rows: () => ({
                count: () => grid.selected.length,
                data: () => ROWS.filter(row => grid.selected.includes(row.id)),
            }),
            // As DataTables does it: the callback, if any, runs after a draw.
            ajax: { reload: cb => { grid.reloads++; grid.fire('draw'); if (cb) { cb(); } } },
        },
    };
    return grid;
};

// One page. `missing` names the elements the server left out. `refuse` names
// the subs that the server refuses.
const page = (script, root, missing = [], refuse = []) => {
    const els = {}, grids = {}, posts = [], notes = [];
    let confirmed = null, conditions = [];
    const el = sel => els[sel] = els[sel] || {
        value: '', text: '', props: {}, on: {}, classes: { 'd-none': true }, shown: false,
        attrs: {
            '#hardwaremodel-hosts': { 'data-model': '1' },
            [root]: {
                'data-model': '1', 'data-confirm-apply': 'Run?', 'data-edit-title': 'Edit rule',
                'data-edit-commit': 'Update rule', 'data-pick-maker': 'Pick', 'data-apply-failed': 'Saved, not applied',
            },
        }[sel] || {},
    };
    const known = sel => {
        if (missing.includes(sel)) {
            return false;
        }
        return sel === root || (root === '#hardwaremodel-rules' && sel === '#hardwaremodel-hosts')
            || !/^#hardwaremodel-(rules|bundles|images|hosts|list|unassigned|minimums-table|bios-profiles)$/.test(sel);
    };
    const $ = sel => {
        if (typeof sel === 'function') {
            return sel();
        }
        const e = known(sel) ? el(sel) : null;
        const set = {
            length: e ? 1 : 0,
            attr: name => e ? e.attrs[name] : undefined,
            val: function(v) { if (!arguments.length) { return e ? e.value : undefined; } if (e) { e.value = v; } return set; },
            text: function(v) { if (!arguments.length) { return e ? e.text : ''; } if (e) { e.text = v; } return set; },
            prop: function(n, v) { if (arguments.length < 2) { return e ? e.props[n] : undefined; } if (e) { e.props[n] = v; } return set; },
            toggleClass: (n, v) => { if (e) { e.classes[n] = v; } return set; },
            on: (names, fn) => { names.split(' ').forEach(n => { if (e) { (e.on[n] = e.on[n] || []).push(fn); } }); return set; },
            find: inner => $(sel + ' ' + inner),
            modal: act => { if (e) { e.shown = act === 'show'; } return set; },
            registerTable: () => { grids[sel] = grids[sel] || makeGrid(); return grids[sel].api; },
        };
        return set;
    };
    $.extend = Object.assign;
    $.registerRuleConditions = () => ({
        fill: list => { conditions = list.map(c => Object.assign({}, c)); },
        values: () => conditions,
        fields: () => Object.assign({}, conditions[0], { conditions: JSON.stringify(conditions.slice(1)) }),
    });
    $.escapeHtml = String;
    $.escapedColumn = data => ({ data });
    $.registerGeneralTab = () => {};
    $.hideModal = m => m.modal('hide');
    $.deleteSelected = () => {};
    $.notify = (title, body, type) => notes.push([type, body]);
    $.apiCall = (method, url, body, cb) => {
        const sub = url.match(/&sub=(\w+)/)[1];
        posts.push({ sub, url, body: Object.assign({}, body) });
        cb(refuse.includes(sub) ? { status: 500 } : null);
    };
    const Common = { node: 'hardwaremodel', id: 1 };
    const bootbox = { confirm: (text, cb) => { confirmed = text; cb(confirmAnswer); } };
    let confirmAnswer = true;
    new Function('$', 'Common', 'bootbox', helpers)($, Common, bootbox);
    // The words the server draws for an add.
    el('#hardwaremodel-rule-modal .modal-title').text = 'Add a rule';
    el('#hardwaremodel-rule-commit').text = 'Add rule';
    new Function('$', 'jQuery', 'Common', 'bootbox', fs.readFileSync(dir + 'hardwaremodel/' + script, 'utf8'))(
        $, $, Common, bootbox
    );
    return {
        posts, notes, grids,
        subs: () => posts.map(p => p.sub),
        rules: grids['#hardwaremodel-rules-table'],
        answer: ok => { confirmAnswer = ok; },
        confirmed: () => confirmed,
        off: sel => el(sel).props.disabled,
        tick: () => { el('#hwm-rule-apply').props.checked = true; },
        ticked: () => !!el('#hwm-rule-apply').props.checked,
        set: (sel, v) => { el(sel).value = v; },
        click: sel => (el(sel).on.click || []).forEach(fn => fn({ preventDefault() {} })),
        dialog: () => [
            el('#hardwaremodel-rule-modal').shown, el('#hardwaremodel-rule-modal .modal-title').text,
            el('#hardwaremodel-rule-commit').text,
        ],
        type: (name, v) => { conditions[0][name] = v; },
        values: () => [el(MAKER).value].concat(flat(conditions)),
    };
};
const EDIT = '#hardwaremodel-rule-edit', ADD = '#hardwaremodel-rule-add', COMMIT = '#hardwaremodel-rule-commit';
const REMOVE = '#hardwaremodel-rule-remove', APPLY = '#hardwaremodel-apply';
const tab = (missing, refuse) => page('fog.hardwaremodel.edit.js', '#hardwaremodel-rules', missing, refuse);

// The buttons and the selection.
let p = tab();
same('no row at the start: Edit and Remove are off', [true, true], [p.off(EDIT), p.off(REMOVE)]);
p.rules.select([11]);
same('one row: Edit and Remove are on', [false, false], [p.off(EDIT), p.off(REMOVE)]);
p.rules.select([11, 12]);
same('two rows: Edit is off, Remove is on', [true, false], [p.off(EDIT), p.off(REMOVE)]);
p.rules.select([11]);
p.rules.selected = [];
p.rules.fire('draw');
same('a draw that drops the selection turns both off', [true, true], [p.off(EDIT), p.off(REMOVE)]);
p.rules.selected = [11];
p.rules.fire('draw');
same('a draw that keeps one row turns Edit on', false, p.off(EDIT));

// The values of the row, and the save.
p.click(EDIT);
same('Edit opens the dialog with its own words', [true, 'Edit rule', 'Update rule'], p.dialog());
same('Edit loads the row, the manufacturer by its id, and every condition',
    ['3', ['sysversion', 'prefix', 'THINK'], ['caseasset', 'prefix', 'SALE']], p.values());
p.type('pattern', 'THINKPAD');
p.click(COMMIT);
same('one post, to editrule of the page model', ['../management/index.php?node=hardwaremodel&sub=editrule&id=1'], p.posts.map(x => x.url));
same('the post names the rule and its values',
    {
        modelID: '1', manufacturerID: '3', apply: 0, source: 'sysversion', mode: 'prefix', pattern: 'THINKPAD',
        conditions: '[{"source":"caseasset","mode":"prefix","pattern":"SALE"}]', ruleID: 11,
    }, p.posts[0].body);
same('the box off runs no rules', ['editrule'], p.subs());
same('a good save closes the dialog and reloads the grid', [false, 1], [p.dialog()[0], p.rules.reloads]);

// Any manufacturer.
p.rules.select([12]);
p.click(EDIT);
same('Any manufacturer loads as 0', ['0', ['sysserial', 'exact', 'N/A']], p.values());

// Add rule after an edit is the add dialog again.
p.click(ADD);
same('Add after Edit has the words of an add', [true, 'Add a rule', 'Add rule'], p.dialog());
same('Add after Edit holds nothing of the row', ['', ['sysproduct', 'exact', '']], p.values());
p.click(COMMIT);
same('Add with no manufacturer is refused before a post', [1, [['error', 'Pick']]], [p.posts.length, p.notes]);
p.set(MAKER, '3');
p.type('mode', 'suffix');
p.type('pattern', 'PAD');
p.click(COMMIT);
same('Add after Edit posts to addrule and names no rule',
    ['addrule', '1', false], [p.posts[1].sub, p.posts[1].body.modelID, 'ruleID' in p.posts[1].body]);
p.rules.select([11]);
p.click(EDIT);
p.click(EDIT);
p.click(ADD);
same('Add keeps what the last Add had chosen, as before', ['3', ['sysproduct', 'suffix', '']], p.values());

// A refused save leaves the dialog open and runs nothing.
p = tab([], ['editrule']);
p.rules.select([11]);
p.click(EDIT);
p.tick();
p.click(COMMIT);
same('a refused save keeps the dialog and runs no rules', [true, ['editrule'], 0, false],
    [p.dialog()[0], p.subs(), p.rules.reloads, p.off(COMMIT)]);

// The box: off on every open, and one run after a good save.
p = tab();
p.rules.select([11]);
p.click(EDIT);
p.tick();
p.click(EDIT);
same('the box is off when Edit opens', false, p.ticked());
p.tick();
p.click(ADD);
same('the box is off when Add opens', false, p.ticked());
p.click(EDIT);
p.tick();
p.click(COMMIT);
same('the box on: the save, then the rules, with no question', [['editrule', 'applyrules'], null], [p.subs(), p.confirmed()]);
same('the save says that the rules run after it', 1, p.posts[0].body.apply);
same('a run reloads the Hosts tab', 1, p.grids['#hardwaremodel-hosts-table'].reloads);
same('a run that worked adds no message', [], p.notes);
p = tab();
p.click(ADD);
p.set(MAKER, '0');
p.tick();
p.click(COMMIT);
same('the box on Add rule runs the rules too', ['addrule', 'applyrules'], p.subs());
p = tab([], ['applyrules']);
p.rules.select([11]);
p.click(EDIT);
p.tick();
p.click(COMMIT);
same('the save works and the run fails: the page says so, and the dialog is closed',
    [[['error', 'Saved, not applied']], false, 1, false],
    [p.notes, p.dialog()[0], p.rules.reloads, p.off(APPLY)]);

// What the server left out: no box, no Add, no Edit.
p = tab(['#hwm-rule-apply', APPLY, ADD]);
p.rules.select([11]);
p.click(EDIT);
p.click(COMMIT);
same('with no box the save runs no rules', ['editrule'], p.subs());

// Apply rules now: one shared function on three pages.
[
    ['fog.hardwaremodel.edit.js', '#hardwaremodel-rules', '#hardwaremodel-hosts-table'],
    ['fog.hardwaremodel.list.js', '#hardwaremodel-list', '#dataTable'],
    ['fog.hardwaremodel.unassigned.js', '#hardwaremodel-unassigned', '#hardwaremodel-unassigned-table'],
].forEach(([script, root, grid]) => {
    const q = page(script, root);
    q.answer(false);
    q.click(APPLY);
    same(script + ': the button asks, and a No runs nothing', ['Run?', []], [q.confirmed(), q.subs()]);
    q.answer(true);
    q.click(APPLY);
    same(script + ': a Yes runs the rules once and reloads the grid', [['applyrules'], 1, false],
        [q.subs(), q.grids[grid].reloads, q.off(APPLY)]);
});
process.exit(fail ? 1 : 0);
JS
