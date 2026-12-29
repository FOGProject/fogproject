#!/bin/bash
#
# Agent/Client Settings in the browser (#4043).
#
# THE RISK. One page is drawn on two nodes, and each part belongs to one of
# them. A request that takes the node or the ID from the address of the page
# goes to the wrong node, or to the module that was open before.
#
# This EXECUTES fog.service.overview.js, the shared fog.overview.js and the
# real $.registerAssociationTab() of fog.common.js on a jsdom page with the
# real jQuery. The test records each request and each grid.
#
#  - from both nodes, and after a click on another module: the settings save,
#    the hosts grid and the hosts save go to their own node, with the ID of the
#    module that is open;
#  - a list with no counts shows no badge, and a real 0 shows as 0;
#  - the check box of a host is ticked only for a host that is on, and it is
#    off (disabled) for a user who may not change hosts;
#  - a pane with only one of the two parts works;
#  - the grid of the module before is taken down.
#
# Needs node and jsdom (tests/lib/find-jsdom.js). With one of them missing the
# test FAILS if CI is set, and prints SKIP otherwise.
#
# Usage: bash tests/client-settings-page-js.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u

ROOT="$(cd "$(dirname "$0")/.." && pwd)"

if ! command -v node >/dev/null 2>&1; then
    [ -n "${CI:-}" ] && { echo "FAIL: node is not installed"; exit 1; }
    echo "SKIP: node is not installed"
    exit 0
fi

node - "$ROOT" <<'NODEEOF'
'use strict';

const fs = require('fs');
const path = require('path');
const root = process.argv[2];
const js = path.join(root, 'packages/web/management/js');
const jsdom = require(path.join(root, 'tests/lib/find-jsdom.js'))(root);
if (!jsdom) {
    console.log((process.env.CI ? 'FAIL' : 'SKIP') + ': jsdom was not found (set FOG_JSDOM_PATH, or npm install jsdom)');
    process.exit(process.env.CI ? 1 : 0);
}

let failed = 0;
let passed = 0;
function check(name, got, want) {
    if (JSON.stringify(got) === JSON.stringify(want)) {
        passed++;
        return;
    }
    failed++;
    console.log('FAIL: ' + name + '\n      got  ' + JSON.stringify(got) + '\n      want ' + JSON.stringify(want));
}

const read = file => fs.readFileSync(path.join(js, file), 'utf8');
const common = read('fog/fog.common.js');
function cut(start, end) {
    const from = common.indexOf(start);
    const to = common.indexOf(end, from);
    if (from < 0 || to < 0) {
        console.log('FAIL: fog.common.js has no ' + start);
        process.exit(1);
    }
    return common.slice(from, to + end.length);
}
const helpers = ['$.escapeHtml', '$.apiCall', '$.fogDefaults', '$.getSelectedIds', '$.checkItemUpdate', '$.deleteAssociated', '$.registerAssociationTab']
    .map(name => cut(name + ' = function(', '\n}')).join(';\n') + ';\n';
const sources = [helpers, read('fog/fog.overview.js'), read('fog/service/fog.service.overview.js')];

const attr = value => JSON.stringify(value).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;');
// What the page draws, cut to what the scripts use.
const shell = (node, selected) => '<div id="modules-overview" data-node="' + node + '" data-list-sub="getOverviewModules"'
    + ' data-items-key="modules" data-badge-key="hosts" data-selected="' + selected + '" data-i18n="' + attr({noItems: 'None.', loadFail: 'Unable.'}) + '">'
    + '<input type="search" id="modules-overview-search"><div id="modules-overview-list"></div><p id="modules-overview-more"></p>'
    + '<div id="modules-overview-pane"></div></div>';
// What overviewPane() draws, cut the same way.
const settings = (short, edit) => {
    const at = '../management/index.php?node=service&amp;sub=edit&amp;tab=service-' + short;
    return '<form id="' + short + 'update-form" method="post" action="' + at + '"><input type="checkbox" name="isEnabled" checked>'
        + '<input name="tme" value="' + short + '">'
        + (edit ? '<button type="button" id="' + short + '-update" class="btn module-settings-update" method="post" action="' + at + '"></button>' : '')
        + '</form>';
};
const hosts = (id, edit) => {
    const props = 'method="post" action="../management/index.php?node=module&amp;sub=edit&amp;id=' + id + '&amp;tab=module-host"';
    return '<table id="module-host-table"><tbody></tbody></table>'
        + (edit ? '<button id="module-host-send" ' + props + '></button><button id="module-host-remove" ' + props + '></button>'
            + '<div id="hostDelModal"><button id="confirmhostDeleteModal"></button></div>' : '');
};

/** The page on one node, with its list drawn. */
function open(node, selected, modules) {
    const dom = new jsdom.JSDOM('<!doctype html><body>' + shell(node, selected) + '</body>', {
        runScripts: 'outside-only',
        url: 'https://fog.example/fog/management/index.php?node=' + node
    });
    const win = dom.window;
    const p = {win: win, gets: [], posts: [], grids: [], selected: ['7', '9']};
    win.setInterval = () => 0;
    win.eval(read('jquery.min.js'));
    const $ = win.$;
    win.Pace = {track: fn => fn()};
    // The ID and the node of the URL: what a wrong request would use.
    win.Common = {node: node, id: 99, iCheck: () => {}};
    $.notifyFromAPI = () => {};
    $.hideModal = () => {};
    $.fn.modal = function() { return this; };
    $.ajax = (a, b) => {
        const o = b || a;
        (/^post$/i.test(o.type || 'get') ? p.posts : p.gets).push(o);
    };
    // DataTables, as far as the two scripts ask for it.
    $.fn.registerTable = function(onSelect, options) {
        const rows = {count: () => p.selected.length, deselect: () => {}, ids: () => ({toArray: () => p.selected})};
        const t = {
            url: options.ajax.url, options: options, destroyed: 0, handlers: {}, element: this,
            on: (name, fn) => { t.handlers[name] = fn; return t; }, off: () => t,
            rows: () => rows, draw: () => t, settings: () => [{bInitialised: true}],
            destroy: () => { t.destroyed++; }
        };
        p.grids.push(t);
        return t;
    };
    sources.forEach(source => win.eval(source));
    p.answer = (sub, what) => {
        const i = p.gets.findIndex(o => o.url.includes('sub=' + sub));
        return p.gets.splice(i, 1)[0].success(what);
    };
    p.pick = id => win.document.querySelector('#modules-overview-list a[data-id="' + id + '"]')
        .dispatchEvent(new win.MouseEvent('click', {bubbles: true, cancelable: true}));
    p.click = id => $('#' + id).trigger('click');
    /** Draws a row for each host in the open grid, as DataTables does. */
    p.boxes = associations => {
        const t = p.grids[p.grids.length - 1];
        const render = t.options.columnDefs.filter(d => d.render).pop().render;
        t.element.find('tbody').html(associations.map((a, i) => '<tr><td>' + render(null, 'display', {id: i + 1, association: a}) + '</td></tr>').join(''));
        t.handlers.draw();
        return t.element.find('input').toArray();
    };
    p.answer('getOverviewModules', {modules: modules, more: false});
    return p;
}
const counted = [{id: 1, name: 'one', hosts: 0}, {id: 2, name: 'two', hosts: 12}];
const uncounted = counted.map(m => ({id: m.id, name: m.name, badgeClass: 'text-bg-secondary'}));
const badges = p => [...p.win.document.querySelectorAll('#modules-overview-list a')].map(a => [...a.querySelectorAll('.badge')].map(b => b.textContent));
const last = list => list[list.length - 1];

for (const node of ['service', 'module']) {
    let p = open(node, 1, counted);
    check(node + ': the pane is asked for on the node of the page', p.gets.map(o => o.url),
        ['../management/index.php?node=' + node + '&sub=overviewPane&id=1']);
    p.answer('overviewPane', settings('first', true) + hosts(1, true));
    p.pick(2);
    p.answer('overviewPane', settings('second', true) + hosts(2, true));

    check(node + ': the grid of the module before is taken down', p.grids.map(t => t.destroyed), [1, 0]);
    check(node + ': each grid is of node=module, with its own module', p.grids.map(t => t.url),
        [1, 2].map(id => '../management/index.php?node=module&sub=getHostsList&id=' + id));

    p.click('second-update');
    check(node + ': Update saves the form that is open, once', p.posts.map(o => [o.url, o.data]),
        [['../management/index.php?node=service&sub=edit&tab=service-second', 'isEnabled=on&tme=second&update']]);
    check(node + ': Update is off while it saves', p.win.$('#second-update').prop('disabled'), true);
    last(p.posts).success({});
    check(node + ': and on again after it', p.win.$('#second-update').prop('disabled'), false);
    check(node + ': Enter in a field does not send the browser away',
        p.win.document.getElementById('secondupdate-form').dispatchEvent(new p.win.Event('submit', {bubbles: true, cancelable: true})), false);

    const hostsUrl = '../management/index.php?node=module&sub=edit&id=2&tab=module-host';
    p.posts.length = 0;
    p.click('module-host-send');
    p.click('module-host-remove');
    p.click('confirmhostDeleteModal');
    check(node + ': Add and Remove', p.posts.map(o => [o.url, o.data]), [
        [hostsUrl, {confirmadd: 1, additems: ['7', '9']}],
        [hostsUrl, {confirmdel: 1, remitems: ['7', '9']}]
    ]);

    const boxes = p.boxes(['associated', 'dissociated']);
    check(node + ': a host that is on is ticked, one that is not on is not', boxes.map(b => [b.checked, b.disabled]), [[true, false], [false, false]]);
    p.posts.length = 0;
    boxes.forEach(b => { b.checked = !b.checked; p.win.$(b).trigger('change'); });
    check(node + ': a check box saves its own host', p.posts.map(o => [o.url, o.data]), [
        [hostsUrl, {confirmdel: 1, remitems: ['1']}],
        [hostsUrl, {confirmadd: 1, additems: ['2']}]
    ]);
}

// ----- the badge

check('the counts show, a 0 too', badges(open('service', 0, counted)), [['0'], ['12']]);
check('a user who may not see hosts gets no badge', badges(open('service', 0, uncounted)), [[], []]);

// ----- a user who may see hosts, and not change them

let p = open('module', 2, counted);
p.answer('overviewPane', settings('second', false) + hosts(2, false));
check('without module.edit every check box is off, ticked or not',
    p.boxes(['associated', 'dissociated']).map(b => [b.checked, b.disabled]), [[true, true], [false, true]]);

// ----- one part only

p = open('service', 2, uncounted);
p.answer('overviewPane', settings('second', true));
p.click('second-update');
check('no hosts card: no grid, and Update works', [p.grids.length, p.posts.length], [0, 1]);
p.pick(1);
p.answer('overviewPane', settings('first', true));
check('and the next module opens', p.win.document.querySelectorAll('#firstupdate-form').length, 1);
p = open('module', 2, counted);
p.answer('overviewPane', hosts(2, true));
p.click('module-host-send');
check('no settings: the grid and Add work', [p.grids.length, p.posts.length], [1, 1]);

if (failed) {
    process.exit(1);
}
console.log('ok  ' + passed + ' checks passed');
NODEEOF
