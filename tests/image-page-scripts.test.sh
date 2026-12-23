#!/bin/bash
#
# Two image pages, their shipped scripts run in node on a jQuery stand-in:
#
# - Architectures: a click on Update posts the form, and the button works
#   again after the answer.
# - Multicast: the script draws the table again only from its timer. The saved
#   state of a table comes from the server, and a draw before it throws in
#   DataTables.
#
#   tests/image-page-scripts.test.sh
#
# Needs node. Skips (exit 0) when it is absent.
#
# Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

command -v node >/dev/null 2>&1 || {
    echo "SKIP: node is not installed"
    exit 0
}

node - "$HERE/../packages/web/management/js/fog/image/" <<'EOF'
const fs = require('fs');
let fail = 0;
function check(label, ok) {
    console.log((ok ? 'ok: ' : 'FAIL: ') + label);
    fail += ok ? 0 : 1;
}
function run(file) {
    const seen = {click: {}, posted: [], disabled: {}, draws: 0, timers: []};
    const table = new Proxy(function() {}, {
        get: (t, key) => 'draw' === key ? () => { seen.draws++; return table; } : () => table,
    });
    const $ = (sel) => {
        const known = {
            0: {},
            on: (name, fn) => { if ('click' === name) { seen.click[sel] = fn; } return el; },
            prop: (name, value) => { if ('disabled' === name) { seen.disabled[sel] = value; } return el; },
            processForm: (done) => { seen.posted.push([sel, done]); return el; },
            registerTable: () => table,
        };
        const el = new Proxy(known, {get: (t, key) => key in t ? t[key] : () => el});
        return el;
    };
    $.registerReloadToggle = () => {};
    new Function('$', 'jQuery', 'Common', 'document', 'setTimeout', 'clearTimeout',
        fs.readFileSync(process.argv[2] + file, 'utf8'))(
        $, $, {node: 'image', search: ''}, {body: {contains: () => true}},
        (fn, ms) => { seen.timers.push([fn, ms]); return seen.timers.length; }, () => {});
    return seen;
}

const arch = run('fog.image.architectures.js');
const click = arch.click['#architectures-send'];
check('Architectures: Update has a click handler', 'function' === typeof click);
if (click) {
    click({preventDefault: () => {}});
    check('... it posts the form', 1 === arch.posted.length && '#architectures-form' === arch.posted[0][0]);
    check('... the button is off during the post', true === arch.disabled['#architectures-send']);
    if (arch.posted.length) {
        arch.posted[0][1](null, {});
    }
    check('... and on after the answer', false === arch.disabled['#architectures-send']);
}

const cast = run('fog.image.multicast.js');
check('Multicast: no draw while the table loads, got ' + cast.draws, 0 === cast.draws);
check('... a timer is set', 1 === cast.timers.length && 5000 === cast.timers[0][1]);
if (cast.timers.length) {
    const before = cast.draws;
    cast.timers[0][0]();
    check('... the timer draws once', before + 1 === cast.draws);
    check('... and sets the next one', 2 === cast.timers.length);
}
process.exit(fail ? 1 : 0);
EOF
