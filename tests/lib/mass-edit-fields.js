'use strict';
// The page half of tests/mass-edit-fields.test.php: the Mass Edit form the real
// endpoint rendered, in jsdom, with jQuery, select2, fog.common.js and
// fog.conditional.fields.js, opened by $.registerMassEdit() and driven by real
// events.
//
//   node mass-edit-fields.js form.json repo-root
const fs = require('fs');
const [file, repo] = process.argv.slice(2);
const jsdom = require('./find-jsdom.js')(repo);
if (!jsdom) {
    console.log((process.env.CI ? 'FAIL' : 'SKIP') + ': jsdom is not installed');
    process.exit(process.env.CI ? 1 : 0);
}
const markup = JSON.parse(fs.readFileSync(file, 'utf8')).form;
const js = repo + '/packages/web/management/js/';
const read = name => fs.readFileSync(js + name, 'utf8');

let failed = 0;
function check(name, ok) {
    console.log((ok ? 'PASS: ' : 'FAIL: ') + name);
    failed += ok ? 0 : 1;
}

(async function () {
    const w = new jsdom.JSDOM('<!doctype html><body>'
        + '<button id="open">o</button><div id="massEditModal"><div class="modal-dialog">'
        + '<div id="massedit-form-holder"></div><button id="massEditSend">s</button>'
        + '</div></div></body>', {
        runScripts: 'outside-only',
        pretendToBeVisual: true,
        virtualConsole: new jsdom.VirtualConsole(),
        url: 'http://localhost/fog/management/index.php'
    }).window;
    w.eval(read('jquery.min.js'));
    const $ = w.jQuery;
    w.Pace = {track: fn => fn()};
    w.eval(read('select2.full.min.js'));
    w.eval(read('fog/fog.common.js'));
    w.eval(read('fog/fog.conditional.fields.js'));
    $.fn.modal = function () {
        return this;
    };
    $.ajaxTransport('+*', () => ({
        send: (headers, done) => done(200, 'OK', {
            text: JSON.stringify({msg: markup, count: 2})
        }, 'Content-Type: application/json'),
        abort: () => {}
    }));
    const settle = () => new Promise(done => w.setTimeout(done, 80));
    await settle();
    $.registerMassEdit({button: '#open', selection: () => ({hosts: [12, 13]})});
    $('#open').trigger('click');
    await settle();
    // What the page's own set-up does for a form that arrived by AJAX.
    $('.fog-select2').select2();
    await settle();

    const form = w.document.getElementById('host-massedit-form');
    const el = id => w.document.getElementById(id);
    const set = async (id, value) => {
        el(id).value = value;
        el(id).dispatchEvent(new w.Event('change', {bubbles: true}));
        $(el(id)).trigger('change.select2');
        await settle();
    };
    const sent = () => new w.FormData(form);
    const controls = key => Array.from(form.querySelectorAll(
        '[name="value[' + key + ']"], [name^="value[' + key + ']["]'
    ));
    const posts = key => controls(key).every(c => sent().has(c.name));
    const silent = key => controls(key).every(c => !sent().has(c.name));

    // field key -> what it is, and a value to set in each of its controls
    const fields = {
        kernelArgs: ['a text', ['quiet']],
        printerLevel: ['a select', ['2']],
        window: ['a composite', ['08:00', '17:00']],
        kernel: ['the kernel picker', ['Image']],
        location: ['a plugin field', ['4']]
    };
    for (const [key, [what, values]] of Object.entries(fields)) {
        const action = 'massedit-action-' + key;
        const found = controls(key);
        check(what + ': the form has its value control', found.length === values.length);
        check(what + ': No change disables it, on screen, and it does not post',
            found.every(c => c.disabled && !c.closest('.d-none:not(input)'))
            && silent(key) && sent().get('action[' + key + ']') === 'leave');
        await set(action, 'set');
        found.forEach((c, i) => {
            c.value = values[i];
        });
        check(what + ': Set enables it, and it posts its value',
            found.every(c => !c.disabled) && posts(key)
            && found.every((c, i) => sent().get(c.name) === values[i]));
        const clear = !!el(action).querySelector('option[value="clear"]');
        if (clear) {
            await set(action, 'clear');
            check(what + ': Clear disables it, and it does not post',
                found.every(c => c.disabled) && silent(key)
                && sent().get('action[' + key + ']') === 'clear');
        }
        await set(action, 'leave');
        check(what + ': back to No change, it does not post',
            found.every(c => c.disabled) && silent(key));
    }
    check('every field offered Clear', Object.keys(fields).every(
        key => !!el('massedit-action-' + key).querySelector('option[value="clear"]')
    ));
    check('a field that was never touched is disabled',
        controls('description').length === 1 && controls('description')[0].disabled);

    // ----- the two parts of a boot-file picker
    for (const key of ['kernel', 'init']) {
        const action = 'massedit-action-' + key;
        const picker = el('massedit-value-' + key + '-picker');
        const input = el('massedit-value-' + key);
        const select2 = () => !!picker.nextElementSibling
            && picker.nextElementSibling.classList.contains('select2-container--disabled');
        check(key + ': No change disables the picker, and its select2 box',
            picker.disabled && select2());
        check(key + ': the manual input is hidden and disabled',
            input.disabled && input.classList.contains('d-none'));
        await set(action, 'set');
        check(key + ': Set enables the picker, and the input stays hidden',
            !picker.disabled && !select2() && input.classList.contains('d-none'));
        await set(picker.id, '__fog_manual__');
        check(key + ': on manual, the input shows, enabled, and its row stays',
            !input.disabled && !input.classList.contains('d-none')
            && !input.closest('.row.d-none'));
        input.value = 'typed_' + key;
        check(key + ': the typed name posts', sent().get('value[' + key + ']') === 'typed_' + key);
        await set(action, 'leave');
        check(key + ': on manual and No change, the input is disabled and does not post',
            input.disabled && !sent().has('value[' + key + ']'));
    }

    process.exit(failed ? 1 : 0);
})().catch(e => {
    console.log('FAIL: ' + (e && e.stack || e));
    process.exit(1);
});
