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
    $.map = (list, fn) => list.map((v, i) => fn(v, i));
    $.each = (list, fn) => list.forEach((v, i) => fn(i, v));
    $.trim = (v) => String(v).trim();
    $.registerGeneralTab = () => {};
    $.guardConfirm = () => ({canceled: () => false});
    $.registerReloadToggle = () => { seen.toggle = true; };
    $.ajax = (opts) => { if (opts.success) { opts.success(answer); } };
    return {$, seen};
}
function run(file, page, answer) {
    const {$, seen} = jquery(page, answer);
    new Function('$', 'jQuery', 'Common', 'Pace', 'bootbox', read(file))(
        $, $, {node: 'x', id: 1}, {track: (fn) => fn(), ignore: (fn) => fn()}, {}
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

    let seen = run('hardwaremodel/fog.hardwaremodel.edit.js',
        {'#hardwaremodel-rules': {'data-model': '1', 'data-may-deleterule': flag}});
    check('rule Remove ' + who,
        shows(row(seen.grids['#hardwaremodel-rules-table'], {id: 1}), 'hardwaremodel-rule-remove'));

    seen = run('hardwaremodel/fog.hardwaremodel.unassigned.js',
        {'#hardwaremodel-unassigned': {'data-may-addrule': flag}});
    check('Create rule ' + who,
        shows(row(seen.grids['#hardwaremodel-unassigned-table'], {id: 1}), 'hardwaremodel-create-rule'));

    // Each right alone, so one control cannot follow the right of another.
    for (const [sub, mark] of [
        ['deletemanufacturer', 'hardwaremanufacturer-delete'],
        ['editmanufacturer', 'hardwaremanufacturer-rename'],
        ['addalias', 'hardwaremanufacturer-alias"'],
        ['deletealias', 'hardwaremanufacturer-alias-remove'],
    ]) {
        const attrs = {};
        for (const other of ['deletemanufacturer', 'editmanufacturer', 'addalias', 'deletealias']) {
            attrs['data-may-' + other] = (other === sub) === may ? '1' : '';
        }
        seen = run('hardwaremodel/fog.hardwaremodel.manufacturers.js',
            {'#hardwaremanufacturer-list': attrs});
        const html = row(seen.grids['#hardwaremanufacturer-table'],
            {id: 1, name: 'Dell', aliases: [{id: 2, alias: 'DELL'}]});
        check('manufacturers ' + sub + ' ' + who, shows(html, mark));
        check('manufacturers ' + sub + ' ' + who + ': the alias shows', html.includes('DELL'));
    }

    for (const role of ['kernel', 'initrd']) {
        seen = run('kernels/fog.kernels.' + role + '.js',
            may ? {'#download-send': {}} : {}, {data: [{}]});
        check(role + ' row Download ' + who,
            shows(row(seen.grids['#dataTable'], {}), 'fog-row-download'));
    }

    seen = run('plugin/fog.plugin.list.js', may ? {'#update': {}} : {});
    check('plugin Update available ' + who, shows(
        seen.grids['#dataTable'].columnDefs[0].render('p', 'display', {id: 1, needsupdate: 1}),
        'plugin-update-btn'
    ));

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
    // The image rows and the group rows are drawn after a click, by functions
    // of the same script.
    const remote = read('remoteserver/fog.remoteserver.list.js');
    const imageRow = remote.match(/  function imageRow\([\s\S]*?\n  \}\n/)[0];
    let drawFlag = 'may-edit';
    const draw = new Function('t', 'e', 'size', 'states', imageRow + 'return imageRow;')(
        (key) => key === drawFlag ? flag : key.startsWith('may-') ? '1' : 'x', String, String, {linkConflict: 'k'});
    check('remote server Unlink ' + who,
        shows(draw({id: 1}, {id: 2, link: {id: 3, state: 'k'}}), 'remoteserver-unlink'));
    // Pull has its own flag: it also needs the right to create an image.
    drawFlag = 'may-pull';
    check('remote server Pull ' + who, shows(draw({id: 1}, {id: 2}), 'remoteserver-pull-open'));
    // Pull group too: it creates a group and hosts.
    const groupsAt = remote.indexOf("get('getRemoteGroups&id='");
    const groupsFn = remote.slice(remote.indexOf('function(err, res) {', groupsAt),
        remote.indexOf("btn.text(t('hide-groups'));", groupsAt)) + '}';
    let groups = '';
    new Function('t', 'e', 'card', 'box', '$', 'return ' + groupsFn)(
        (key) => key === 'may-pull-group' ? flag : key.startsWith('may-') ? '1' : 'x', String,
        {data: () => 1}, {html: (h) => { groups = h; }}, jquery({}).$
    )(null, {sites: [{id: 1, name: 'n'}], data: [{name: 'Lab'}]});
    check('remote server Pull group ' + who, shows(groups, 'remoteserver-pull-group'));
    check('remote server group site ' + who, shows(groups, 'remoteserver-pull-site'));
    check('remote server group name ' + who, groups.includes('Lab'));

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

// "Run this task again" shows only for a row whose type the page lists.
{
    const recent = read('task/fog.task.list.js').match(/  function buildRecent\(pane\) \{[\s\S]*?\n  \}\n/)[0];
    for (const [label, page, want] of [
        ['the deploy type only', {'#recent-run-config': {'data-types': '1'}}, [true, false, false]],
        ['no host task right', {'#recent-run-config': {'data-types': ''}}, [false, false, false]],
        ['every right', {'#recent-run-config': {'data-types': '1,2,8'}}, [true, true, true]],
        ['no list on the page', {}, [false, false, false]],
    ]) {
        const {$, seen} = jquery(page);
        new Function('$', 'Common', recent + 'buildRecent({});')($, {node: 'x'});
        const grid = seen.grids['#recent-tasks-table'];
        const link = grid.columnDefs.find((d) => d.targets === 6).render;
        // The grid sends the type as text or as a number.
        const got = ['1', 2, '8'].map((typeID) =>
            link(1, 'display', {hostid: 1, typeID}).includes('taskitem'));
        check('run again, ' + label, JSON.stringify(got) === JSON.stringify(want));
        check('run again, ' + label + ': seven columns', grid.columns.length === 7);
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
    new Function('$', bind + 'bindPaneButtons({id: "active"});')(scope);
    check('task pane with ' + label, seen.toggle === want);
}

console.log(fail ? fail + ' of ' + count + ' checks failed' : 'ok  ' + count + ' checks passed');
process.exit(fail ? 1 : 0);
EOF
