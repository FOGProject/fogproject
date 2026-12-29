#!/bin/bash
#
# Two image pages and the shared table code, the shipped scripts run in node on
# a jQuery stand-in:
#
# - Architectures: a click on Update posts the form, and the button works
#   again after the answer.
# - Multicast: the script draws the table again only from its timer. The saved
#   state of a table comes from the server, and a draw before it throws in
#   DataTables.
# - registerTable(): a draw is held until the saved state is there, for a page
#   that opens with ?search=.
# - Enable, Disable, Replicate on and Replicate off (#3843): the buttons are
#   off with no row selected, Disable and Replicate off ask first, and an
#   Overview shows the one button that changes the setting.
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
    $.bindMulticastGeneration = () => {};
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

const common = fs.readFileSync(process.argv[2] + '../fog.common.js', 'utf8');
const hold = (common.match(/^function fogHoldEarlyDraw\(table\) \{[\s\S]*?^\}/m) || [''])[0];
check('registerTable() holds an early draw', '' !== hold && /fogHoldEarlyDraw\(\$\(this\)\.DataTable\(opts\)\)/.test(common));
if (hold) {
    const settings = {bInitialised: false};
    let args = [];
    const table = {settings: () => [settings], search: () => table, draw: (how) => { args.push(how); return table; }};
    const held = new Function(hold + '; return fogHoldEarlyDraw;')()(table);
    check('... no draw before the saved state', held === held.search('x').draw(false) && 0 === args.length);
    settings.bInitialised = true;
    check('... and each draw after it', held === held.draw(false) && 1 === args.length && false === args[0]);
}

// The item switch functions, on buttons that are plain objects.
const switches = (common.match(/^\$\.itemSwitch = [\s\S]*?(?=^\/\/ \$\.registerMassEdit\()/m) || [''])[0];
check('fog.common.js has the item switch functions', '' !== switches);
if ('' !== switches) {
    const button = (field, value, confirm) => {
        const attrs = {'data-field': field, 'data-value': value, 'data-confirm': confirm};
        const el = {
            attr: (name) => attrs[name],
            prop: (name, on) => { el[name] = on; return el; },
            toggleClass: (name, on) => { el[name] = on; return el; },
        };
        return el;
    };
    const all = [button('isEnabled', '1'), button('isEnabled', '0', 'sure?'),
        button('toReplicate', '1'), button('toReplicate', '0', 'sure?')];
    const seen = {posts: [], asked: [], text: {}, draws: 0};
    let selected = [], clicked = null, changed = null, present = all;
    // The arrow that opens the menu of a split button.
    const arrow = {
        prop: (name, on) => { arrow[name] = on; return arrow; },
        each: (fn) => fn.call(arrow),
    };
    // Bootstrap: hide() does nothing on an arrow that is off.
    const menu = {open: false, hide: () => { if (!arrow.disabled) { menu.open = false; } }};
    const bootstrap = {Dropdown: {getInstance: (el) => el === arrow ? menu : null}};
    const set = {
        get length() { return present.length; },
        prop: (name, on) => { present.forEach((b) => b.prop(name, on)); return set; },
        on: (name, fn) => { clicked = fn; return set; },
        each: (fn) => present.forEach((b) => fn.call(b)),
        siblings: (sel) => '.dropdown-toggle' === sel ? arrow : null,
    };
    const $ = (sel) => 'string' !== typeof sel ? sel : / ?\.item-switch$/.test(sel) ? set
        : {text: (value) => { seen.text[sel] = value; }};
    $.getSelectedIds = () => selected;
    $.apiCall = (method, url, data, cb) => seen.posts.push([method, url, data, cb]);
    new Function('$', 'Common', 'bootbox', 'window', 'bootstrap', switches)(
        $, {node: 'image'}, {confirm: (text, cb) => seen.asked.push([text, cb])}, {bootstrap}, bootstrap
    );
    const table = {on: (names, fn) => { changed = [names, fn]; }, draw: (how) => { seen.draws++; seen.how = how; changed[1](); }};
    const off = () => all.map((b) => b.disabled ? 1 : 0).join('');
    const click = (n) => clicked.call(all[n], {preventDefault: () => {}});

    present = [];
    $.registerItemSwitch({});
    check('Item switch: a list with no buttons binds nothing', null === clicked && null === changed);
    present = all;
    $.registerItemSwitch(table);
    check('... off while nothing is selected, and so is the arrow of the menu', '1111' === off() && true === arrow.disabled);
    click(0);
    click(1);
    check('... a click on a menu that stayed open sends and asks nothing', 0 === seen.posts.length && 0 === seen.asked.length);
    check('... the table says when that changes', /select/.test(changed[0]) && /deselect/.test(changed[0]) && /draw/.test(changed[0]));
    selected = ['7', '9'];
    changed[1]();
    check('... on with a row selected', '0000' === off() && false === arrow.disabled);

    click(0);
    check('Enable asks nothing and posts once', 0 === seen.asked.length && 1 === seen.posts.length);
    check('... to the page of the list, with no "id": ' + JSON.stringify(seen.posts[0]),
        JSON.stringify(['post', '../management/index.php?node=image&sub=itemswitch', {items: ['7', '9'], field: 'isEnabled', value: '1'}])
            === JSON.stringify(seen.posts[0].slice(0, 3)));
    check('... the button is off during the post', '1000' === off());
    seen.posts[0][3]({status: 400});
    check('... a refusal draws the list again, on the same page, and the button works', 1 === seen.draws && false === seen.how && '0000' === off());

    click(1);
    check('Disable asks first', 1 === seen.asked.length && 'sure?' === seen.asked[0][0] && 1 === seen.posts.length);
    seen.asked[0][1](false);
    check('... Cancel posts nothing', 1 === seen.posts.length);
    menu.open = true;
    selected = [];
    changed[1]();
    check('... a menu that is open closes when the last row is deselected', false === menu.open && true === arrow.disabled);
    selected = ['7', '9'];
    changed[1]();
    click(3);
    seen.asked[1][1](true);
    check('Replicate off posts after OK', 2 === seen.posts.length && 'toReplicate' === seen.posts[1][2].field && '0' === seen.posts[1][2].value);
    selected = [];
    seen.posts[1][3](null);
    check('... and the buttons are off when the rows are gone', '1111' === off());

    const i18n = {enabledOn: 'E1', enabledOff: 'E0', replicateOn: 'R1', replicateOff: 'R0'};
    const hidden = () => all.map((b) => b['d-none'] ? 1 : 0).join('');
    $.itemSwitchState('#x', {enabled: true, replicate: false}, i18n);
    check('Overview: the text of both settings', 'E1' === seen.text['#x-enabled'] && 'R0' === seen.text['#x-replicate']);
    check('... and the button that changes each one, hidden: ' + hidden(), '1001' === hidden());
    $.itemSwitchState('#x', {enabled: false, replicate: true}, i18n);
    check('... swapped after another person changed them', '0110' === hidden() && 'E0' === seen.text['#x-enabled']);
}
process.exit(fail ? 1 : 0);
EOF
