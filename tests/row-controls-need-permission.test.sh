#!/bin/bash
#
# The controls a script draws, or arms, show only to a user whose post the
# server accepts. The page says which through a data-may-<sub> attribute or
# through the button it left out (named-action-buttons-need-permission.test.php).
#
#   tests/row-controls-need-permission.test.sh
#
# The shipped scripts run in node on a small jQuery stand-in, so this checks
# what they draw, not how they are written.
#
# Needs node. Skips (exit 0) when it is absent.
#
# Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

command -v node >/dev/null 2>&1 || {
    echo "SKIP: node is not installed"
    exit 0
}

node - "$HERE/../packages/web/management/js/fog/" <<'EOF'
const fs = require('fs');
const dir = process.argv[2];
let fail = 0;
let count = 0;
function check(label, ok) {
    count++;
    if (!ok) {
        console.log('FAIL: ' + label);
        fail++;
    }
}
const read = (file) => fs.readFileSync(dir + file, 'utf8');

// page: {selector: {attribute: value}}. A selector that is not in it is an
// element the page left out. Every method a script calls and this does not
// know returns the element, so a chain goes on.
function jquery(page, answer) {
    const seen = {grids: {}, html: {}, props: []};
    const table = new Proxy(function() {}, {
        get: (t, key) => key === Symbol.toPrimitive ? () => '' : () => table,
    });
    const $ = function(sel) {
        if (typeof sel === 'function') {
            return sel();
        }
        const attrs = page[sel];
        const known = {
            length: attrs ? 1 : 0,
            attr: (name) => attrs ? attrs[name] : undefined,
            hasClass: (name) => !!attrs && (attrs.class || '').split(' ').includes(name),
            text: () => 'x',
            data: () => undefined,
            val: () => '',
            html: function(value) { seen.html[sel] = value; return el; },
            prop: function(name, value) { seen.props.push([sel, name, value]); return el; },
            registerTable: (onSelect, opts) => { seen.grids[sel] = opts; return table; },
        };
        const el = new Proxy(known, {get: (t, key) => key in t ? t[key] : () => el});
        return el;
    };
    $.escapeHtml = String;
    $.escapedColumn = (data) => ({data, render: (d) => String(d)});
    $.fn = {dataTable: {render: {text: () => String}}};
    $.map = (list, fn) => list.map((v, i) => fn(v, i));
    $.each = (list, fn) => list.forEach((v, i) => fn(i, v));
    $.trim = (v) => String(v).trim();
    $.registerGeneralTab = () => {};
    $.guardConfirm = () => ({canceled: () => false});
    $.registerRuleConditions = () => ({fill: () => {}, values: () => [], fields: () => ({})});
    $.registerApplyRules = () => {};
    $.registerReloadToggle = () => { seen.toggle = true; };
    $.ajax = (opts) => { if (opts.success) { opts.success(answer); } };
    return {$, seen};
}
function run(file, page, answer) {
    const {$, seen} = jquery(page, answer);
    new Function('$', 'jQuery', 'Common', 'Pace', 'bootbox', 'window', read(file))(
        $, $, {node: 'x', id: 1}, {track: (fn) => fn(), ignore: (fn) => fn()}, {}, {}
    );
    return seen;
}
// Every cell of one row, as a string.
const row = (grid, data) => grid.columns.map((c) => c.render
    ? c.render(data[c.data], 'display', data)
    : (c.defaultContent || '')).join('');

for (const may of [true, false]) {
    const flag = may ? '1' : '';
    const who = may ? 'with the right' : 'without the right';
    const shows = (html, mark) => may === html.includes(mark);

    // The page draws the actions of these grids below the rows, and leaves out
    // the ones the user may not post. The script must still build its grid
    // without them, and a row holds no control either way.
    for (const [file, root, grid, buttons] of [
        ['hardwaremodel/fog.hardwaremodel.edit.js', {'#hardwaremodel-rules': {'data-model': '1'}},
            '#hardwaremodel-rules-table', ['#hardwaremodel-rule-add', '#hardwaremodel-rule-edit', '#hardwaremodel-rule-remove']],
        ['hardwaremodel/fog.hardwaremodel.edit.js', {'#hardwaremodel-minimums-table': {}, '#hardwaremodel-minimums': {}},
            '#hardwaremodel-minimums-table', ['#hardwaremodel-minimum-form', '#hardwaremodel-minimum-add',
                '#hardwaremodel-minimum-edit', '#hardwaremodel-minimum-remove']],
        ['hardwaremodel/fog.hardwaremodel.unassigned.js', {'#hardwaremodel-unassigned': {}},
            '#hardwaremodel-unassigned-table', ['#hardwaremodel-create-rule']],
        ['kernels/fog.kernels.kernel.js', {'#fos-update-channel': {}}, '#dataTable', ['#download-send']],
        ['kernels/fog.kernels.initrd.js', {'#fos-update-channel': {}}, '#dataTable', ['#download-send']],
    ]) {
        const page = Object.assign({}, root);
        if (may) {
            buttons.forEach((id) => { page[id] = {}; });
        }
        const built = run(file, page, {data: [{}]}).grids[grid];
        check(file + ' ' + who + ': the grid is built', !!built);
        check(file + ' ' + who + ': no button in a row',
            !!built && !row(built, {id: 1}).includes('<button'));
    }

    // The rows of the firmware minimums have ticks only for the user who also
    // gets the dialogs. undefined is the default of registerTable().
    const minimums = Object.assign({'#hardwaremodel-minimums-table': {}, '#hardwaremodel-minimums': {}},
        may ? {'#hardwaremodel-minimum-form': {}} : {});
    check('firmware minimums ' + who + ': the ticks', (may ? undefined : false)
        === run('hardwaremodel/fog.hardwaremodel.edit.js', minimums, {}).grids['#hardwaremodel-minimums-table'].select);

    // Update available is a badge, so everyone sees it.
    let seen = run('plugin/fog.plugin.list.js', may ? {'#update': {}} : {});
    const badge = seen.grids['#dataTable'].columnDefs[0].render('p', 'display', {id: 1, needsupdate: 1});
    check('plugin Update available ' + who, badge.includes('badge') && !badge.includes('<button'));

    const states = JSON.stringify({pinNew: 'n', pinChanged: 'c', needsToken: 't', ready: 'r'});
    for (const [state, mark] of [['n', 'remoteserver-confirm-pin'], ['c', 'remoteserver-pin-input'],
        ['t', 'remoteserver-save-token'], ['r', 'remoteserver-edit"']]) {
        seen = run('remoteserver/fog.remoteserver.list.js',
            {'#remoteserver-cards': {'data-states': states, 'data-may-edit': flag}}, {data: [{id: 1, state}]});
        const html = seen.html['#remoteserver-cards'];
        check('remote server ' + mark + ' ' + who, shows(html, mark));
        check('remote server ' + state + ' ' + who + ': no Delete', !html.includes('remoteserver-delete'));
        check('remote server ' + state + ' ' + who + ': Test stays', html.includes('remoteserver-test-run'));
    }
    seen = run('remoteserver/fog.remoteserver.list.js',
        {'#remoteserver-cards': {'data-states': states, 'data-may-delete': flag}}, {data: [{id: 1, state: 'r'}]});
    check('remote server Delete ' + who, shows(seen.html['#remoteserver-cards'], 'remoteserver-delete'));
    // Pull firmware follows the answer of the list (canPullFirmware).
    seen = run('remoteserver/fog.remoteserver.list.js',
        {'#remoteserver-cards': {'data-states': states}}, {data: [{id: 1, state: 'r', canPullFirmware: may}]});
    check('remote server Pull firmware ' + who,
        shows(seen.html['#remoteserver-cards'], 'remoteserver-pull-firmware'));
    // The buttons below the source lists are drawn after a click, by functions
    // of the same script. Each call has every right but the one of its own flag.
    const remote = read('remoteserver/fog.remoteserver.list.js');
    const cut = (name) => remote.match(new RegExp('  function ' + name + '\\([\\s\\S]*?\\n  \\}\\n'))[0];
    const draw = (name, gate, ...args) => new Function('t', 'e', cut('actionGroup') + cut(name) + 'return ' + name + ';')(
        (key) => key === gate ? flag : key.startsWith('may-') ? '1' : 'x', String)(...args);
    const edit = draw('imageButtons', 'may-edit');
    for (const button of ['unlink', 'accept', 'pull-now', 'auto-on', 'auto-off']) {
        check('remote server ' + button + ' ' + who, shows(edit, 'remoteserver-' + button + '"'));
    }
    check('remote server Pull stays ' + who + ' to edit', edit.includes('remoteserver-pull-open"'));
    // Pull has its own flag: it also needs the right to create an image.
    const pull = draw('imageButtons', 'may-pull');
    check('remote server Pull ' + who, shows(pull, 'remoteserver-pull-open"'));
    check('remote server Unlink stays ' + who + ' to pull', pull.includes('remoteserver-unlink"'));
    // Pull group too: it creates a group and hosts. The site is in its dialog.
    check('remote server Pull group ' + who, shows(draw('groupButtons', 'may-pull-group'), 'remoteserver-pull-group"'));
    check('remote server group site ' + who,
        shows(draw('siteOptions', 'may-pull-group', [{id: 1, name: 'n'}]), '<option value="1">n'));
    check('remote server Pick snapin ' + who,
        shows(draw('snapinButtons', 'may-pick-snapin'), 'remoteserver-pick-snapin"'));

    // The MAC description pencil follows the lock on its form's Update.
    const host = read('host/fog.host.edit.js');
    const at = host.indexOf('btn-sm p-0 me-1 macdesc-edit"');
    const from = host.lastIndexOf('render: function(data, type, row) {', at) + 'render: '.length;
    const pencil = new Function('$', 'return ' + host.slice(from, host.indexOf('\n                },', at))
        + '\n}')(jquery({'#macdesc-send': {class: may ? '' : 'd-none'}}).$);
    check('MAC pencil ' + who, shows(pencil('d', 'display', {}), 'macdesc-edit'));

    // The MAC radio and checkboxes save on change, so they lock with it too.
    const macAt = host.indexOf('function() {', host.indexOf("macsTable.on('draw',"));
    const macPage = jquery({'#macdesc-send': {class: may ? '' : 'd-none'}});
    new Function('$', 'Common', 'onMacsRadioSelect', 'onMacsCheckboxSelect',
        '(' + host.slice(macAt, host.indexOf('\n    });', macAt)) + '\n})();')(
        macPage.$, {iCheck: () => {}}, null, null);
    check('MAC cells ' + who, may !== macPage.seen.props.some(
        (p) => p[0] === '#host-macaddresses-table tbody :input' && p[1] === 'disabled' && p[2] === true));

    // An association cell saves on change, so it locks with Add selected.
    const common = read('fog.common.js');
    const assoc = common.match(/\$\.registerAssociationTab = function\(opts\) \{[\s\S]*?\n\};\n/)[0];
    const page = jquery({'#a-b-send': {class: may ? '' : 'd-none'}, '#a-b-remove': {}});
    const handlers = {};
    const grid = new Proxy({}, {get: (t, key) => key === 'on'
        ? (name, fn) => { handlers[name] = fn; return grid; }
        : () => ({count: () => 0, off: () => grid, on: () => grid})});
    const real = page.$;
    const $ = (sel) => sel === '#a-b-table' ? {registerTable: () => grid} : real(sel);
    Object.assign($, real);
    new Function('$', 'Common', assoc)($, {node: 'x', id: 1, iCheck: () => {}});
    $.registerAssociationTab({slug: 'a-b', item: 'b', sub: 's'});
    handlers.draw();
    check('association cells ' + who, may !== page.seen.props.some(
        (p) => p[0] === '#a-b-table tbody :input' && p[1] === 'disabled' && p[2] === true));
}

// Create New User, Group and User Group on a site page preselect that site,
// and keep it as the default after the form resets.
{
    const {$} = jquery({});
    const wired = {};
    $.registerAssociationTab = () => ({});
    $.registerCreateAndAssociate = (slug, table, opts) => { wired[slug] = opts || {}; };
    new Function('$', 'Common', read('site/fog.site.edit.js'))($, {id: 7});
    for (const slug of ['site-user', 'site-group', 'site-usergroup']) {
        const calls = [];
        const el = (name) => new Proxy({}, {get: (t, key) => (...args) => {
            calls.push([name, key, ...args].join(' '));
            return key === 'find' || key === 'filter' ? el(args[0]) : el(name);
        }});
        if (wired[slug].onForm) {
            wired[slug].onForm(el('form'));
        }
        check(slug + ' create form: this site is the value', calls.includes('select[name="site"] val 7'));
        check(slug + ' create form: this site is the default', calls.includes('[value="7"] attr selected selected'));
    }
    check('the grants tabs preselect nothing', !wired['site-grantusergroup'].onForm);
}

// The site grants tabs lock the rows the server refuses, and only those.
for (const [file, slug] of [['role/fog.role.edit.js', 'role-site'], ['usergroup/fog.usergroup.edit.js', 'usergroup-sitegrant']]) {
    check(slug + ' uses the locking tab',
        read(file).includes("$.registerSiteGrantTab('" + slug + "')"));
}
{
    const source = read('fog.common.js').match(/\$\.registerSiteGrantTab = function\(slug\) \{[\s\S]*?\n\};\n/);
    check('the locking tab exists', !!source);
    const data = [{id: 1, locked: true}, {id: 2, locked: false}, {id: 3, locked: true}];
    let selected = [];
    const {$, seen} = jquery({'#role-site-associate-1': {}, '#role-site-associate-2': {}, '#role-site-associate-3': {}});
    const handlers = {};
    const grid = {
        on: (name, fn) => { handlers[name] = fn; return grid; },
        rows: (pick, mod) => ({
            data: () => ({each: (fn) => data.forEach((r) => fn(r))}),
            deselect: () => {
                selected = selected.filter((id) => !(mod && mod.selected
                    && pick(id - 1, data[id - 1])));
            },
        }),
    };
    let opts = null;
    $.registerAssociationTab = (o) => { opts = o; return grid; };
    if (source) {
        new Function('$', source[0])($);
        $.registerSiteGrantTab('role-site');
        opts.onDraw(grid);
        check('locked site boxes', JSON.stringify(seen.props) === JSON.stringify(
            [['#role-site-associate-1', 'disabled', true], ['#role-site-associate-3', 'disabled', true]]));
        // Select All, then one row.
        selected = [1, 2, 3];
        handlers.select({}, grid, 'row');
        check('Select All keeps only the live site', JSON.stringify(selected) === '[2]');
    }
}

// "Run this task again" is on only for a row whose type the page lists.
{
    const recent = read('task/fog.task.list.js').match(/  function recentRunTarget\(row\) \{[\s\S]*?\n  \}\n/)[0];
    for (const [label, page, want] of [
        ['the deploy type only', {'#recent-run-config': {'data-types': '1'}}, [true, false, false]],
        ['no host task right', {'#recent-run-config': {'data-types': ''}}, [false, false, false]],
        ['every right', {'#recent-run-config': {'data-types': '1,2,8'}}, [true, true, true]],
        ['no list on the page', {}, [false, false, false]],
    ]) {
        const {$} = jquery(page);
        const target = new Function('$', recent + 'return recentRunTarget;')($);
        // The grid sends the type as text or as a number.
        const got = ['1', 2, '8'].map((typeID) => target({hostid: 1, typeID}) !== null);
        check('run again, ' + label, JSON.stringify(got) === JSON.stringify(want));
        check('run again, ' + label + ': no host, no run', target({hostid: null, typeID: '1'}) === null);
    }
}

// Without Cancel Selected, a task pane still arms its reload toggle.
const bind = read('task/fog.task.list.js').match(/  function bindPaneButtons\(pane\) \{[\s\S]*?\n  \}\n/)[0];
for (const [label, page, want] of [
    ['the toggle alone', {'.reload-toggle': {}}, true],
    ['no footer', {}, undefined],
]) {
    const {$, seen} = jquery(page);
    const scope = (sel) => ({find: (inner) => $(inner)});
    Object.assign(scope, $);
    new Function('$', bind + 'bindPaneButtons({id: "active", table: {on: function() {}}});')(scope);
    check('task pane with ' + label, seen.toggle === want);
}

console.log(fail ? fail + ' of ' + count + ' checks failed' : 'ok  ' + count + ' checks passed');
process.exit(fail ? 1 : 0);
EOF
