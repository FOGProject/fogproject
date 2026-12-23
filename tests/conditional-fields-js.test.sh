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
