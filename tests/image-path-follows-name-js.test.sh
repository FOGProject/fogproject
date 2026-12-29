#!/bin/sh
# New Image and Edit Image: the path follows the name until the user changes
# the path (#3629). The three shipped page scripts and the shipped mirror()
# run in node on a jQuery stand-in with two real fields.
#
# Usage: sh tests/image-path-follows-name-js.test.sh
# Exit status 0 = pass or skip, 1 = fail.
if ! command -v node >/dev/null 2>&1; then
    echo "SKIP image path follows name: node is not installed"
    exit 0
fi
cd "$(dirname "$0")/.." || exit 1
node - <<'JS'
const fs = require('fs');
const dir = 'packages/web/management/js/fog/';
const common = fs.readFileSync(dir + 'fog.common.js', 'utf8');
const from = common.indexOf('$.fn.mirror = function(');
const mirror = common.slice(from, common.indexOf('\n};\n', from) + 4);
let fail = 0;
const same = (what, want, got) => {
    const ok = want === got;
    fail += ok ? 0 : 1;
    console.log((ok ? 'ok: ' : 'FAIL: ') + what + (ok ? '' : ': want "' + want + '", got "' + got + '"'));
};

// One page: the fields, and the two things a user does with them.
const page = (file, path) => {
    const field = value => ({ value, on: {}, selectionStart: 0, selectionEnd: 0, setSelectionRange() {} });
    const name = field('');
    const target = field(path);
    const fire = (el, events) => events.forEach(event => (el.on[event] || []).forEach(
        fn => fn.call(el, { preventDefault() {} })
    ));
    const fields = { '#image': name, '.imagename-input': name, '#path': target, '.imagepath-input': target };
    // Any other element answers itself to every call, and is '' as a text.
    const other = new Proxy(function() {}, {
        get: (t, key) => Symbol.toPrimitive === key ? () => '' : other,
        apply: () => other,
    });
    const $ = what => {
        const el = fields[what] || (what && what.setSelectionRange ? what : null);
        if (!el) {
            return what && what.isField ? what : other;
        }
        const set = Object.assign(Object.create($.fn), {
            isField: true,
            0: el,
            length: 1,
            each: fn => { fn.call(el, 0, el); return set; },
            on: (events, fn) => {
                events.split(' ').forEach(event => (el.on[event] = el.on[event] || []).push(fn));
                return set;
            },
            trigger: event => { fire(el, [event]); return set; },
            val: function(value) {
                if (!arguments.length) {
                    return el.value;
                }
                el.value = String(value);
                return set;
            },
        });
        return set;
    };
    $.fn = {};
    ['registerReloadToggle', 'registerGeneralTab', 'registerAssociationTab', 'deleteSelected']
        .forEach(key => { $[key] = () => other; });
    const shared = new Proxy($, { get: (t, key) => key in t ? t[key] : () => other });
    new Function('$', mirror)($);
    new Function('$', 'jQuery', 'Common', 'Pace', 'document', 'window', fs.readFileSync(dir + 'image/' + file, 'utf8'))(
        shared, shared, { search: '', node: 'image' }, other, other, other
    );
    const leave = el => fire(el, ['change', 'blur', 'focusout']);
    return {
        type: (which, text) => {
            const el = 'name' === which ? name : target;
            fire(el, ['focus']);
            if ('' === text) {
                el.value = '';
                fire(el, ['input', 'keyup']);
            }
            for (let i = 1; i <= text.length; i++) {
                el.value = text.slice(0, i);
                fire(el, ['input', 'keyup']);
            }
            leave(el);
        },
        // A paste with the mouse fires no key event.
        paste: text => { name.value = text; fire(name, ['input']); },
        visit: () => { fire(name, ['focus', 'blur', 'focusout']); },
        reset: () => { name.value = ''; target.value = ''; },
        path: () => target.value,
    };
};

['fog.image.add.js', 'fog.image.list.js', 'fog.image.edit.js'].forEach(file => {
    const p = page(file, '');
    p.type('name', 'Win 11');
    same(file + ': the path follows the name, with no space', 'Win11', p.path());
    p.type('name', 'Win 11 Lab');
    same(file + ': and follows it again', 'Win11Lab', p.path());
    p.type('name', 'Lab/Win\\11');
    same(file + ': the path from the name has no slash and no backslash', 'LabWin11', p.path());
    p.type('path', 'lab/w11');
    p.visit();
    same(file + ': a click into the name keeps a typed path', 'lab/w11', p.path());
    p.type('name', 'Other');
    same(file + ': a new name keeps a typed path', 'lab/w11', p.path());
    p.type('path', '');
    p.visit();
    same(file + ': an empty path follows the name again', 'Other', p.path());
    p.type('name', 'Third');
    same(file + ': and goes on', 'Third', p.path());
    p.type('path', 'a b"c');
    same(file + ': a typed path loses the characters it cannot have', 'abc', p.path());
    p.reset();
    p.paste('Pasted');
    same(file + ': after a form reset it follows a pasted name', 'Pasted', p.path());
    p.reset();
    p.type('path', 'Pasted');
    p.type('name', 'New');
    same(file + ': a typed path that is the same as the last copy stays', 'Pasted', p.path());

    const q = page(file, 'stored');
    q.type('name', 'New');
    same(file + ': a path that is there at the start stays', 'stored', q.path());
});
process.exit(fail ? 1 : 0);
JS
