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
# The page half runs the script on a jsdom page and drives it only with real
# events: change, input, reset, click, a node added to the DOM and a form with
# the id prefix of a create modal. It never calls apply() itself.
#
#   tests/conditional-fields-js.test.sh [script]
#
# runs it against another copy of the script, to show that a mutant fails.
#
# Needs node; skips when it is absent.
#
# Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SCRIPT="${1:-$HERE/../packages/web/management/js/fog/fog.conditional.fields.js}"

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

# The page half, on a real DOM. With jsdom missing it FAILS if CI is set.
WEB="$HERE/../packages/web/management/js"
node - "$SCRIPT" "$WEB/jquery.min.js" "$WEB/fog/fog.common.js" "$HERE" <<'NODEEOF' || status=1
'use strict';
const fs = require('fs');
const [script, jquery, common, tests] = process.argv.slice(2);
const jsdom = require(tests + '/lib/find-jsdom.js')(tests + '/..');
if (!jsdom) {
    console.log((process.env.CI ? 'FAIL' : 'SKIP') + ': jsdom is not installed');
    process.exit(process.env.CI ? 1 : 0);
}

let failed = 0;
function check(name, ok) {
    console.log((ok ? 'PASS: ' : 'FAIL: ') + name);
    failed += ok ? 0 : 1;
}

// A page with jQuery and the script, plus fog.common.js when asked.
function page(body, withCommon) {
    const w = new jsdom.JSDOM('<!doctype html><body>' + body + '</body>', {
        runScripts: 'outside-only',
        pretendToBeVisual: true,
        url: 'http://localhost/fog/management/index.php'
    }).window;
    w.frames_ = 0;
    const raf = w.requestAnimationFrame.bind(w);
    w.requestAnimationFrame = run => { w.frames_++; return raf(run); };
    w.eval(fs.readFileSync(jquery, 'utf8'));
    w.Pace = {track: fn => fn()};
    if (withCommon) {
        w.eval(fs.readFileSync(common, 'utf8'));
    }
    w.eval(fs.readFileSync(script, 'utf8'));
    const el = id => w.document.getElementById(id);
    return {
        w: w,
        el: el,
        hidden: id => el(id).classList.contains('d-none'),
        // A real event, as a browser would send it.
        fire: (id, type) => el(id).dispatchEvent(new w.Event(type, {bubbles: true})),
        set: (id, value, type) => {
            el(id).value = value;
            el(id).dispatchEvent(new w.Event(type || 'change', {bubbles: true}));
        },
        tick: () => new Promise(done => w.setTimeout(done, 80))
    };
}

const typeSelect = '<option value="net">n</option><option value="loc">l</option>';
const loc = '\'{"type":["loc"]}\'';
const unticked = '\'{"all":["unchecked"]}\'';

(async function () {
    const p = page('<form id="f"><input type="checkbox" id="all">'
        + '<select id="type">' + typeSelect + '</select><input id="word">'
        + '<div class="row" id="row"><input id="one" required data-show-when=\'{"type":["net"]}\'></div>'
        + '<div id="section" data-show-when=' + loc + ' data-enable-when=' + loc + '>'
        + '<input id="inner" required><input id="off" disabled><input id="free"></div>'
        + '<input id="mine" data-enable-when=' + unticked + '>'
        + '<table data-enable-when=' + unticked + '><tbody><tr><td>'
        + '<input type="checkbox" id="cell"></td></tr></tbody></table>'
        + '<div id="typed" data-show-when=\'{"word":{"not":[""]}}\'>x</div>'
        + '<div id="gone" data-show-when=\'{"nothere":["x"]}\'>'
        + '<input id="lonely" data-require-when=\'{"nothere":["x"]}\'></div>'
        + '</form>'
        // A create modal: its ids are prefixed, and the form says with what.
        // The page's own #type says "net".
        + '<form id="m" data-id-prefix="x-create-">'
        + '<select id="x-create-type">' + typeSelect + '</select>'
        + '<div id="mshow" data-show-when=' + loc + '>y</div></form>');
    const el = p.el;
    el('x-create-type').value = 'loc';
    await p.tick();

    check('at load: a control hides its row, a section hides itself',
        !p.hidden('row') && p.hidden('section'));
    check('a field in a hidden section is not required, and is disabled',
        el('inner').required === false && el('inner').disabled === true);
    check('a missing controller: the field stays shown and not required',
        !p.hidden('gone') && el('lonely').required === false);
    check('a prefixed form reads its own controller, not the page\'s', !p.hidden('mshow'));
    p.set('x-create-type', 'net');
    check('and follows a change of it', p.hidden('mshow'));

    p.set('type', 'loc');
    check('change: applied at once; the section shows, its field required and enabled',
        !p.hidden('section') && el('inner').required && !el('inner').disabled);
    check('a disabled that the page rendered stays', el('off').disabled === true);
    check('the shown control is hidden with its row', p.hidden('row') && !el('one').required);

    let before = p.w.frames_;
    for (let i = 0; i < 10; i++) {
        p.set('word', 'abcdefghij'.slice(0, i + 1), 'input');
    }
    check('input: nothing runs inside the burst', p.hidden('typed'));
    check('input: ten events ask for one frame', p.w.frames_ - before === 1);
    await p.tick();
    check('input: applied at the frame', !p.hidden('typed'));

    p.set('word', '', 'input');
    p.fire('word', 'click');
    check('a click runs a waiting pass first', p.hidden('typed'));
    p.set('word', 'z', 'input');
    el('f').dispatchEvent(new p.w.Event('submit', {bubbles: true, cancelable: true}));
    check('and so does a submit', !p.hidden('typed'));

    el('f').reset();
    await p.tick();
    check('reset: the rules follow the restored values',
        p.hidden('section') && !p.hidden('row'));

    const added = p.w.document.createElement('div');
    added.id = 'added';
    added.setAttribute('data-show-when', '{"type":["loc"]}');
    el('f').appendChild(added);
    await p.tick();
    check('a node added to the page gets its rules', p.hidden('added'));

    el('all').checked = true;
    p.fire('all', 'change');
    check('an enable rule on a table disables its controls', el('cell').disabled === true);
    el('all').checked = false;
    p.fire('all', 'change');
    check('and enables them again', el('cell').disabled === false);

    // A submit has the field locked: the answer goes into the lock's record.
    const $ = p.w.jQuery;
    $('#cell').data('fogPriorDisabled', false).data('fogLockDepth', 1).prop('disabled', true);
    el('all').checked = true;
    p.fire('all', 'change');
    check('a locked field stays locked, and the record takes the answer',
        el('cell').disabled === true && $('#cell').data('fogPriorDisabled') === true);
    $('#cell').removeData('fogPriorDisabled').removeData('fogLockDepth');
    el('all').checked = false;
    p.fire('all', 'change');

    // ----- what the page or a plugin sets later is theirs

    p.set('type', 'loc');
    el('off').disabled = false;
    p.fire('type', 'change');
    check('a plugin enables a control first seen disabled in a section: it stays enabled',
        el('off').disabled === false);
    p.set('type', 'net');
    check('the section still disables it', el('off').disabled === true);
    p.set('type', 'loc');
    check('and it comes back enabled', el('off').disabled === false);

    el('free').required = true;
    p.fire('type', 'change');
    check('a plugin sets required in a section: it stays', el('free').required === true);
    p.set('type', 'net');
    check('hidden, it is not required', el('free').required === false);
    p.set('type', 'loc');
    check('shown again, it is', el('free').required === true);

    el('mine').disabled = true;
    p.fire('type', 'change');
    check('a plugin disables a control with its own rule: it stays disabled',
        el('mine').disabled === true);
    el('mine').disabled = false;
    p.fire('type', 'change');
    check('and enables it again', el('mine').disabled === false);

    // ----- with fog.common.js: the form lock and processForm()

    const rule = '\'{"type":["net"]}\'';
    const c = page('<form id="f" method="post" action="x.php">'
        + '<select id="type" name="type">' + typeSelect + '</select>'
        + '<div data-show-when=' + rule + ' data-enable-when=' + rule + '>'
        + '<input id="net" name="net" value="1"></div>'
        + '<div data-show-when=' + loc + ' data-enable-when=' + loc + '>'
        + '<input id="loc" name="loc" value="2"></div>'
        + '<input id="word" name="word">'
        + '<input id="dep" name="dep" value="3" data-enable-when=\'{"word":[""]}\'>'
        + '</form>', true);
    await c.tick();
    const cf = c.w.jQuery('#f');
    cf.setContainerDisable(true);
    cf.setContainerDisable(false);
    check('after lock and unlock a rule-disabled control stays disabled',
        c.el('loc').disabled && !c.el('net').disabled);
    cf.setContainerDisable(false);
    check('an unlock with no lock leaves it disabled too', c.el('loc').disabled);

    let sent = null;
    c.w.jQuery.apiCall = (method, action, data) => { sent = data; };
    c.set('word', 'typed', 'input');
    cf.processForm();
    check('processForm() posts the end state of a waiting pass',
        !!sent && sent.has('net') && !sent.has('loc') && !sent.has('dep'));

    process.exit(failed ? 1 : 0);
})().catch(e => {
    console.log('FAIL: ' + (e && e.stack || e));
    process.exit(1);
});
NODEEOF
exit $status

