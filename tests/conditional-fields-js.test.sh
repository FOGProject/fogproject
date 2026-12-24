#!/bin/bash
#
# The rule evaluator of the conditional form fields (#3385).
#
#   tests/conditional-fields-js.test.sh
#
# fog.conditional.fields.js shows, hides and requires a field from its
# data-show-when and data-require-when rules. Its two pure functions run here
# under plain node: evaluate() decides a rule, and controllerValue() reads a
# controller. The elements are plain objects with the DOM properties the
# function reads.
#
# Needs node; skips when it is absent.
#
# Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SCRIPT="$HERE/../packages/web/management/js/fog/fog.conditional.fields.js"

[[ -f $SCRIPT ]] || { echo "ERROR: $SCRIPT not found" >&2; exit 1; }
command -v node >/dev/null 2>&1 || { echo "SKIP: node is not installed"; exit 0; }

node - "$SCRIPT" <<'NODEEOF'
'use strict';

const F = require(process.argv[2]);

let failed = 0;
function check(name, got, want) {
    const ok = JSON.stringify(got) === JSON.stringify(want);
    console.log((ok ? 'PASS: ' : 'FAIL: ') + name
        + (ok ? '' : '\n      got ' + JSON.stringify(got)));
    failed += ok ? 0 : 1;
}

const wim = {engine: ['wim']};
check('match', F.evaluate(wim, {engine: 'wim'}), true);
check('no match', F.evaluate(wim, {engine: 'partclone'}), false);
check('any listed value matches', F.evaluate({mode: ['a', 'b']}, {mode: 'b'}), true);
check('the whole value must match', F.evaluate(wim, {engine: 'wimx'}), false);
check('an empty value matches only a listed empty value',
    [F.evaluate(wim, {engine: ''}), F.evaluate({engine: ['']}, {engine: ''})], [false, true]);
check('a number and its text are one value', F.evaluate({level: [1]}, {level: '1'}), true);
check('a value that is not there does not match',
    [F.evaluate(wim, {}), F.evaluate({engine: ['null', 'undefined']}, {engine: null})], [false, false]);
const two = {mode: ['tls'], verify: ['checked']};
check('all the controllers must match', [
    F.evaluate(two, {mode: 'tls', verify: 'checked'}),
    F.evaluate(two, {mode: 'tls', verify: 'unchecked'}),
    F.evaluate(two, {mode: 'none', verify: 'checked'})
], [true, false, false]);
check('one selected option of a multiple select is enough', [
    F.evaluate(wim, {engine: ['partclone', 'wim']}),
    F.evaluate(wim, {engine: []})
], [true, false]);

check('not: any value outside the list', [
    F.evaluate({pin: {not: ['']}}, {pin: 'x'}),
    F.evaluate({pin: {not: ['']}}, {pin: ''}),
    F.evaluate({pin: {not: ['']}}, {pin: []}),
    F.evaluate({pin: {not: ['']}}, {})
], [true, false, false, false]);
check('a multiple select with nothing selected is empty',
    F.evaluate({tags: ['']}, {tags: []}), true);
check('min: a number at or above it', [
    F.evaluate({tme: {min: 5}}, {tme: '5'}),
    F.evaluate({tme: {min: 5}}, {tme: '4'}),
    F.evaluate({tme: {min: 0}}, {tme: ''}),
    F.evaluate({tme: {min: 5}}, {tme: 'x'})
], [true, false, false, false]);
const either = [{type: ['cname']}, {type: ['host'], v6: ['']}];
check('a list of rule sets: any one may match', [
    F.evaluate(either, {type: 'cname', v6: 'a'}),
    F.evaluate(either, {type: 'host', v6: ''}),
    F.evaluate(either, {type: 'host', v6: 'a'})
], [true, true, false]);

// ----- reading a controller

const value = F.controllerValue;
check('a select', value({tagName: 'SELECT', type: 'select-one', value: 'wim'}), 'wim');
check('a multiple select', value({
    tagName: 'SELECT', type: 'select-multiple', multiple: true, value: 'a',
    options: [{value: 'a', selected: true}, {value: 'b', selected: false}, {value: 'c', selected: true}]
}), ['a', 'c']);
check('a textarea', value({tagName: 'TEXTAREA', type: 'textarea', value: 'x'}), 'x');
// value is "on" or "1" whether or not the box is ticked.
const box = checked => ({tagName: 'INPUT', type: 'checkbox', value: 'on', checked});
check('a checkbox', [value(box(true)), value(box(false))], ['checked', 'unchecked']);
check('a checkbox controls a rule', [
    F.evaluate({tls: ['checked']}, {tls: value(box(true))}),
    F.evaluate({tls: ['checked']}, {tls: value(box(false))}),
    F.evaluate({tls: ['unchecked']}, {tls: value(box(false))})
], [true, false, true]);
const span = attributes => ({
    tagName: 'SPAN',
    getAttribute: name => name in attributes ? attributes[name] : null
});
check('a read-only controller states its value in data-value',
    [value(span({'data-value': 'wim'})), F.evaluate(wim, {engine: value(span({'data-value': 'wim'}))})],
    ['wim', true]);
check('a read-only controller with no data-value does not match',
    F.evaluate(wim, {engine: value(span({}))}), false);

process.exit(failed ? 1 : 0);
NODEEOF
status=$?

# The page half: apply() on a real DOM. jsdom is found as in
# form-disable-state.test.sh. With jsdom missing it FAILS if CI is set.
export FOG_TEST_ROOT="$HERE/.."
node - "$SCRIPT" "$HERE/../packages/web/management/js/jquery.min.js" <<'NODEEOF' || status=1
'use strict';
const fs = require('fs');
const path = require('path');
const os = require('os');
const cp = require('child_process');

function findJsdom() {
    const roots = [];
    if (process.env.FOG_JSDOM_PATH) {
        roots.push(process.env.FOG_JSDOM_PATH);
        roots.push(path.join(process.env.FOG_JSDOM_PATH, 'node_modules'));
    }
    roots.push(process.env.FOG_TEST_ROOT);
    const npx = path.join(os.homedir(), '.npm', '_npx');
    try {
        fs.readdirSync(npx).forEach(d => roots.push(path.join(npx, d, 'node_modules')));
    } catch (e) { /* no npx cache */ }
    try {
        roots.push(cp.execSync('npm root -g', {stdio: ['ignore', 'pipe', 'ignore']})
            .toString().trim());
    } catch (e) { /* no npm */ }
    for (const root of roots) {
        try {
            return require(require.resolve('jsdom', {paths: [root]}));
        } catch (e) { /* next */ }
    }
    return null;
}
const jsdom = findJsdom();
if (!jsdom) {
    console.log((process.env.CI ? 'FAIL' : 'SKIP') + ': jsdom is not installed');
    process.exit(process.env.CI ? 1 : 0);
}

let failed = 0;
function check(name, ok) {
    console.log((ok ? 'PASS: ' : 'FAIL: ') + name);
    failed += ok ? 0 : 1;
}
const w = new jsdom.JSDOM('<!doctype html><body>'
    + '<form><input type="checkbox" id="all">'
    + '<select id="type"><option value="net">n</option><option value="loc">l</option></select>'
    + '<div class="row" id="row"><input id="one" required data-show-when=\'{"type":["net"]}\'></div>'
    + '<div id="section" data-show-when=\'{"type":["loc"]}\' data-enable-when=\'{"type":["loc"]}\'>'
    + '<input id="inner" required><input id="off" disabled></div>'
    + '<table data-enable-when=\'{"all":["unchecked"]}\'><tbody><tr><td>'
    + '<input type="checkbox" id="cell"></td></tr></tbody></table>'
    + '</form></body>', {runScripts: 'outside-only'}).window;
w.eval(fs.readFileSync(process.argv[3], 'utf8'));
w.eval(fs.readFileSync(process.argv[2], 'utf8'));
const $ = w.jQuery;
const el = id => w.document.getElementById(id);
const apply = () => w.FogConditionalFields.apply();
const hidden = id => el(id).classList.contains('d-none');

apply();
check('a control hides its row, a section hides itself',
    !hidden('row') && hidden('section'));
check('a field in a hidden section is not required, and is disabled',
    el('inner').required === false && el('inner').disabled === true);
el('type').value = 'loc';
apply();
check('the section shows, and its field is required and enabled again',
    !hidden('section') && el('inner').required && !el('inner').disabled);
check('a disabled that the page rendered stays', el('off').disabled === true);
check('the shown control is hidden with its row', hidden('row') && !el('one').required);
el('all').checked = true;
apply();
check('an enable rule on a table disables its controls', el('cell').disabled === true);
el('all').checked = false;
apply();
check('and enables them again', el('cell').disabled === false);
// A submit has the field locked: the answer goes into the lock's record.
$('#cell').data('fogPriorDisabled', false).data('fogLockDepth', 1).prop('disabled', true);
el('all').checked = true;
apply();
check('a locked field stays locked, and the record takes the answer',
    el('cell').disabled === true && $('#cell').data('fogPriorDisabled') === true);

process.exit(failed ? 1 : 0);
NODEEOF
exit $status
