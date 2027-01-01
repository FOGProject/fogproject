#!/bin/bash
#
# Storage Sync in the browser: the buttons and the two dialogs of the Overview,
# and the buttons of the three tables of the list page (#3844).
#
# THE RISK. A button changes an item of another page. The user can select
# another item, or open the dialog again, while a request runs. Then an answer
# must not change what the user sees now, and a click must never change another
# item than the one it names.
#
# This EXECUTES fog.syncpath.overview.js, fog.syncpath.list.js, the shared
# fog.overview.js and the real switch, list page and create dialog functions of
# fog.common.js on a jsdom page with the real jQuery. The test records each
# request and answers it when it wants to. The dialog, select2 and the form post
# are stand-ins.
#
#  - a switch posts to the page of the item, and the list and the pane load
#    again, also after a refusal;
#  - the add sends what the Storage Groups tab of the item sends. A refusal
#    keeps the dialog open with the reason. A 404 also loads the list again;
#  - the selection changes while a request runs: the new selection stays;
#  - the dialog was opened again while a request ran: the old answer does not
#    close it or write in it;
#  - the item list of the dialog: the URL of each type, and no item of another
#    type;
#  - Type goes with the list request;
#  - the pane of an image has integrity badges and no tiles;
#  - the create opens the new item, also when a filter or the search hides it.
#    A second click, and Enter while the request runs, send nothing;
#  - the list page: the buttons of a table send the rows of that table to the
#    page of its items. A create opens the page of the new item, and draws the
#    table again when the answer has no id (#4219).
#
# Needs node and jsdom (tests/lib/find-jsdom.js). With one of them missing the
# test FAILS if CI is set, and prints SKIP otherwise.
#
# Usage: bash tests/syncpath-overview-js.test.sh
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
const helpers = cut('$.escapeHtml = function(', '\n}\n') + cut('$.getSelectedIds = function(', '\n};\n')
    + cut('$.itemSwitch = function(', '\n};\n') + cut('function fogMenuToggle(', '\n}\n') + cut('$.registerItemSwitch = function(', '\n};\n')
    + cut('$.registerCreateModal = function(', '\n};\n') + cut('$.registerListPage = function(', '\n};\n')
    + cut('var TOAST_CARRY_KEY = ', '\n};\n') + cut('$.apiErrorText = function(', '\n};\n');

const i18n = {master: 'Master', member: 'Member', noRows: 'None.', states: {insync: 'In sync'}, notChecked: 'Not checked', cycle: '%s', noCycle: '-'};
const attr = value => JSON.stringify(value).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;');
// What SyncPathManagement::overview() draws, cut to what the scripts use.
const overviewMarkup = '<button id="createnew"></button><button id="syncpath-overview-additem"></button>'
    + '<div id="syncpath-overview" data-node="syncpath" data-list-sub="getOverviewSyncItems" data-items-key="items" data-badge-key="problems"'
    + ' data-id-param="item" data-default-kind="syncpath" data-selected="0" data-i18n="' + attr({noItems: 'None.', more: '%d', loadFail: 'Unable.'}) + '">'
    + '<select id="syncpath-overview-filter-itemtype" data-filter-name="itemtype"><option value="0">All</option><option value="3">Images</option></select>'
    + '<select id="syncpath-overview-filter-group" data-filter-name="group"><option value="0">All</option></select>'
    + '<select id="syncpath-overview-filter-storagenode" data-filter-name="storagenode"><option value="0">All</option></select>'
    + '<input type="search" id="syncpath-overview-search"><div id="syncpath-overview-list"></div><p id="syncpath-overview-more"></p>'
    + '<div id="syncpath-overview-pane"></div></div>'
    + '<div id="createnewModal"><form id="create-form"></form><button id="send"></button></div>'
    + '<div id="syncpath-addgroup-modal"><select id="syncpath-addgroup-kind"><option value="">-</option><option value="snapin">S</option>'
    + '<option value="image">I</option></select><select id="syncpath-addgroup-item"></select>'
    + '<select id="syncpath-addgroup-group"><option value="">-</option><option value="3">Extra</option></select>'
    + '<p id="syncpath-addgroup-error" data-required="Choose."></p><button id="syncpath-addgroup-send"></button></div>';
// What overviewPane() draws, cut the same way.
const pane = (kind, id, name) => '<div id="syncpath-overview-settings" data-item-id="' + id + '" data-kind="' + kind + '" data-name="' + attr(name).slice(6, -6) + '">'
    + '<button class="item-switch" data-field="isEnabled" data-value="0" data-node="' + kind + '" data-confirm="Sure?"></button>'
    + '<button class="item-switch" data-field="toReplicate" data-value="1" data-node="' + kind + '"></button>'
    + '<button id="syncpath-overview-addgroup"></button></div>'
    + '<div id="syncpath-overview-card" data-item-id="' + id + '" data-kind="' + kind + '" data-i18n="' + attr(i18n) + '">'
    + '<table id="syncpath-overview-nodes"><tbody></tbody></table></div>';
const items = [
    {id: 1, kind: 'syncpath', name: 'Sync item: drivers', problems: 0, badgeClass: 'text-bg-warning'},
    {id: 1, kind: 'snapin', name: 'Snapin: agent', problems: 0, badgeClass: 'text-bg-warning'},
    {id: 1, kind: 'image', name: 'Image: <img src=x>', problems: 0, badgeClass: 'text-bg-warning'}
];

/** A page with the scripts. p.posts and p.gets hold the requests. */
function page(markup, scripts) {
    // jsdom cannot open another page. It reports each try as an error.
    const vc = new jsdom.VirtualConsole();
    vc.on('jsdomError', e => {
        if (!/Not implemented: navigation/.test(String(e && e.message))) {
            throw e;
        }
        p.opened++;
    });
    const dom = new jsdom.JSDOM('<!doctype html><body>' + markup + '</body>', {
        runScripts: 'outside-only',
        virtualConsole: vc,
        url: 'https://fog.example/fog/management/index.php?node=syncpath&sub=overview'
    });
    const win = dom.window;
    const p = {win: win, gets: [], posts: [], modals: [], forms: [], asked: [], select2: {}, tables: {}, opened: 0};
    win.setInterval = () => 0;
    win.eval(read('jquery.min.js'));
    const $ = win.$;
    $.ajax = o => { p.gets.push(o); };
    $.apiCall = (method, url, data, cb) => { p.posts.push({method: method, url: url.replace('../management/index.php?', ''), data: data, cb: cb}); };
    $.hideModal = m => { p.modals.push('hide ' + $(m).attr('id')); };
    $.fn.modal = function(what) { p.modals.push(what + ' ' + this.attr('id')); return this; };
    $.fn.registerModal = function() {};
    $.fn.processForm = function(cb) { p.forms.push([this.attr('id'), cb]); };
    $.fn.select2 = function(o) { p.select2[this.attr('id')] = o; return this; };
    win.bootbox = {confirm: (text, cb) => { p.asked.push([text, cb]); }};
    win.Common = {node: 'syncpath'};
    const table = id => {
        const t = {selected: [], draws: 0, handlers: []};
        p.tables[id] = t;
        return {
            on: (names, fn) => { t.handlers.push(fn); },
            draw: () => { t.draws++; },
            rows: () => ({ids: () => ({toArray: () => t.selected})}),
            pick: ids => { t.selected = ids; t.handlers.forEach(fn => fn()); }
        };
    };
    $.fn.registerTable = function() { const id = this.attr('id'); return (p['#' + id] = table(id)); };
    win.eval(helpers);
    scripts.forEach(file => win.eval(read(file)));
    p.$ = $;
    // click(), as a user: a disabled button does nothing.
    p.click = sel => win.document.querySelector(sel).click();
    p.waiting = sub => p.gets.filter(o => !o.answered && new RegExp('sub=' + sub + '(&|$)').test(o.url));
    p.answer = (sub, what) => {
        const o = p.waiting(sub)[0];
        o.answered = true;
        return typeof what === 'number' ? o.error({status: what}) : o.success(what);
    };
    p.pick = (kind, id) => p.click('#syncpath-overview-list a[data-id="' + id + '"][data-kind="' + kind + '"]');
    // The posts, as "url | the data".
    p.sent = () => p.posts.map(o => o.url + ' | ' + JSON.stringify(o.data));
    p.clear = () => { p.gets.length = 0; p.posts.length = 0; p.modals.length = 0; };
    // The pane that is asked for, as kind:id.
    p.panes = () => p.waiting('overviewPane').map(o => /&kind=(\w+)/.exec(o.url)[1] + ':' + /&item=(\d+)/.exec(o.url)[1]);
    p.lists = () => p.waiting('getOverviewSyncItems').length;
    p.error = () => $('#syncpath-addgroup-error').text();
    return p;
}
/** The Overview with one item open. */
function opened(kind, id, name) {
    const p = page(overviewMarkup, ['fog/fog.overview.js', 'fog/syncpath/fog.syncpath.overview.js']);
    p.answer('getOverviewSyncItems', {items: items, more: false});
    p.pick(kind, id);
    p.answer('overviewPane', pane(kind, id, name));
    p.clear();
    return p;
}

// ----- the switches of the pane

let p = opened('image', 1, 'one');
p.click('.item-switch[data-field="toReplicate"]');
check('Replicate on posts to the page of the image', p.sent(), ['node=image&sub=itemswitch | {"items":[1],"field":"toReplicate","value":"1"}']);
check('nothing loads before the answer', [p.lists(), p.panes()], [0, []]);
p.posts[0].cb(null, {});
check('after the answer the list and the pane load', [p.lists(), p.panes()], [1, ['image:1']]);

p = opened('snapin', 1, 'one');
p.click('.item-switch[data-field="isEnabled"]');
check('Disable asks first', [p.asked.map(a => a[0]), p.sent()], [['Sure?'], []]);
p.asked[0][1](false);
check('no: nothing is sent', p.sent(), []);
p.click('.item-switch[data-field="isEnabled"]');
p.pick('syncpath', 1);
p.asked[1][1](true);
check('the click names its item, also when another one is selected before the answer to the question',
    p.sent(), ['node=snapin&sub=itemswitch | {"items":[1],"field":"isEnabled","value":"0"}']);
p.answer('overviewPane', pane('syncpath', 1, 'drivers'));
p.posts[0].cb({status: 404}, {error: 'gone'});
check('a refusal loads the list and the pane that is open now', [p.lists(), p.panes()], [1, ['syncpath:1']]);

// ----- the add, from the pane

p = opened('image', 1, '<img src=x>');
p.click('#syncpath-overview-addgroup');
check('the dialog opens with the image of the pane, and its name is text',
    [p.modals, p.$('#syncpath-addgroup-kind').val(), p.$('#syncpath-addgroup-item').val(), p.$('#syncpath-addgroup-item option').text(), p.$('#syncpath-addgroup-item img').length],
    [['show syncpath-addgroup-modal'], 'image', '1', '<img src=x>', 0]);
p.click('#syncpath-addgroup-send');
check('no storage group: a text, and nothing is sent', [p.error(), p.sent()], ['Choose.', []]);
p.$('#syncpath-addgroup-group').val('3');
p.click('#syncpath-addgroup-send');
check('it sends what the Storage Groups tab sends', p.sent(), ['node=image&sub=edit&id=1&tab=image-storagegroup | {"confirmadd":1,"additems":[3]}']);
p.click('#syncpath-addgroup-send');
check('a second click sends nothing', p.posts.length, 1);
p.posts[0].cb({status: 400}, {error: 'Uses the <b>WIM</b> file.'});
check('a refusal keeps the dialog open, with the reason as text',
    [p.modals.length, p.error(), p.$('#syncpath-addgroup-error b').length, p.$('#syncpath-addgroup-send').prop('disabled'), p.lists()],
    [1, 'Uses the <b>WIM</b> file.', 0, false, 0]);
p.click('#syncpath-addgroup-send');
check('the next try clears the reason', p.error(), '');
p.posts[1].cb({status: 500}, {code: 'server.internal', error: 'No database.', instance: 'urn:fog:request:ab12ab12ab12ab12ab12ab12ab12ab12'});
check('an internal error shows its reference', p.error(), 'No database.\nReference: ab12ab12ab12ab12ab12ab12ab12ab12');
p.click('#syncpath-addgroup-send');
p.posts[2].cb({status: 404}, {error: 'No image exists with ID 1'});
check('the item was deleted: the reason, and the list loads again', [p.error(), p.lists()], ['No image exists with ID 1', 1]);
p.click('#syncpath-addgroup-send');
p.gets.length = 0;
p.modals.length = 0;
p.posts[3].cb(null, {});
check('saved: the dialog closes, and the item opens', [p.modals, p.panes(), p.lists()], [['hide syncpath-addgroup-modal'], ['image:1'], 1]);

// ----- the selection changes while the add runs

p = opened('image', 1, 'one');
p.click('#syncpath-overview-addgroup');
p.$('#syncpath-addgroup-group').val('3');
p.click('#syncpath-addgroup-send');
p.pick('snapin', 1);
p.answer('overviewPane', pane('snapin', 1, 'agent'));
p.posts[0].cb(null, {});
check('the item that the user selected meanwhile stays open', p.panes(), ['snapin:1']);

// ----- the dialog opens again while the add runs

p = opened('image', 1, 'one');
p.click('#syncpath-overview-addgroup');
p.$('#syncpath-addgroup-group').val('3');
p.click('#syncpath-addgroup-send');
p.click('#syncpath-overview-additem');
check('the button works again in the new dialog', p.$('#syncpath-addgroup-send').prop('disabled'), false);
check('the new dialog starts empty', [p.$('#syncpath-addgroup-item').val(), p.$('#syncpath-addgroup-group').val(), p.error()], [null, '', '']);
p.posts[0].cb({status: 400}, {error: 'old'});
check('an old refusal is not written in the new dialog', [p.modals.filter(m => m.startsWith('hide')), p.error()], [[], '']);
p = opened('image', 1, 'one');
p.click('#syncpath-overview-addgroup');
p.$('#syncpath-addgroup-group').val('3');
p.click('#syncpath-addgroup-send');
p.click('#syncpath-overview-additem');
p.posts[0].cb(null, {});
check('an old success does not close the new dialog', p.modals.filter(m => m.startsWith('hide')), []);
p.click('#syncpath-addgroup-send');
check('a text in the dialog', p.error(), 'Choose.');
p.click('#syncpath-overview-additem');
check('... is gone when the dialog opens again', p.error(), '');

// ----- the item list of the dialog

p = opened('image', 1, 'one');
p.click('#syncpath-overview-additem');
const search = p.select2['syncpath-addgroup-item'];
const kind = value => p.$('#syncpath-addgroup-kind').val(value).trigger('change');
check('the item list opens in the dialog', search.dropdownParent.attr('id'), 'syncpath-addgroup-modal');
kind('image');
check('images', [search.ajax.url({}), search.ajax.data({term: 'w'}), search.ajax.processResults({images: [{id: 4, name: 'w'}]}).results],
    ['../management/index.php?node=image&sub=getOverviewImages', {search: 'w'}, [{id: 4, text: 'w'}]]);
p.$('#syncpath-addgroup-item').append(new p.win.Option('w', 4, true, true));
kind('snapin');
check('another type clears the item', p.$('#syncpath-addgroup-item').val(), null);
check('snapins', [search.ajax.url({}), search.ajax.processResults({snapins: [{id: 5, name: 's'}]}).results],
    ['../management/index.php?node=snapin&sub=getOverviewSnapins', [{id: 5, text: 's'}]]);
check('a late answer of the other type gives no item', search.ajax.processResults({images: [{id: 4, name: 'w'}]}).results, []);
kind('');
check('no type: no item list', p.$('#syncpath-addgroup-item').prop('disabled'), true);

// ----- Type, and the pane of an image

p = opened('image', 1, 'one');
p.$('#syncpath-overview-filter-itemtype').val('3').trigger('change');
check('Type goes with the list request', p.waiting('getOverviewSyncItems')[0].data, {search: '', itemtype: 3});
p.answer('overviewPane', pane('image', 1, 'one'));
p.answer('getOverview', {rows: [
    {id: 7, name: '<img src=x>', group: 'Branch', master: true, integrity: {label: 'Failed', color: 'danger'}},
    {id: 8, name: 'B', group: 'Branch', master: false, integrity: {label: 'Verified', color: 'success'}}
]});
check('each node has the integrity badge, and a name is text',
    [[...p.win.document.querySelectorAll('#syncpath-overview-nodes tbody tr')].map(tr => [...tr.cells].map(td => td.textContent)),
        [...p.win.document.querySelectorAll('#syncpath-overview-nodes .badge')].map(b => b.className)],
    [[['<img src=x>', 'Branch', 'Master', 'Failed'], ['B', 'Branch', 'Member', 'Verified']], ['badge text-bg-danger', 'badge text-bg-success']]);

// ----- the create

p = opened('image', 1, 'one');
p.click('#createnew');
p.click('#send');
p.click('#send');
// createModalShow() does this for Enter in a field.
p.$('#send').trigger('click');
check('one create for two clicks and Enter', [p.modals, p.forms.map(f => f[0])], [['show createnewModal'], ['create-form']]);
p.forms[0][1]({status: 400}, {error: 'taken'});
check('a refused create keeps the dialog', [p.modals, p.panes()], [['show createnewModal'], []]);
p.click('#send');
p.forms[1][1](null, {id: 9});
check('a create opens the new item', [p.modals[1], p.panes(), p.lists()], ['hide createnewModal', ['syncpath:9'], 1]);
p = opened('image', 1, 'one');
p.$('#syncpath-overview-filter-itemtype').val('3');
p.$('#syncpath-overview-search').val('win');
p.click('#createnew');
p.click('#send');
p.forms[0][1](null, {id: 9});
check('the filter and the search that hide the new item are cleared', p.waiting('getOverviewSyncItems')[0].data, {search: ''});
p = opened('image', 1, 'one');
p.$('#syncpath-overview-search').val('one');
p.click('#syncpath-overview-addgroup');
p.$('#syncpath-addgroup-group').val('3');
p.click('#syncpath-addgroup-send');
p.posts[0].cb(null, {});
check('an item that is in the list keeps the search', p.waiting('getOverviewSyncItems')[0].data, {search: 'one'});
p = opened('image', 1, 'one');
p.click('#createnew');
p.click('#send');
p.pick('snapin', 1);
p.answer('overviewPane', pane('snapin', 1, 'agent'));
p.forms[0][1](null, {id: 9});
check('the item that the user selected while the create ran stays open', p.panes(), ['snapin:1']);

// ----- the list page

const listButtons = node => '<button class="item-switch ' + node + '" data-node="' + node + '" data-field="toReplicate" data-value="1"></button>';
const listMarkup = ['syncpath', 'snapin', 'image'].map(node => '<div class="btn-actionbox">' + listButtons(node) + '</div>').join('')
    + '<table id="dataTable"></table><table id="syncpath-snapins"></table><table id="syncpath-images"></table>'
    + '<button id="createnew"></button><div id="createnewModal"><form id="create-form"></form><button id="send"></button></div>';
p = page(listMarkup, ['fog/syncpath/fog.syncpath.list.js']);
const states = () => ['syncpath', 'snapin', 'image'].map(node => p.$('.' + node).prop('disabled'));
check('the buttons are off until a row is selected', states(), [true, true, true]);
p['#syncpath-snapins'].pick(['4', '5']);
check('a selected snapin turns on the buttons of the snapins only', states(), [true, false, true]);
p.click('.snapin');
check('they send the snapins to the snapin page', p.sent(), ['node=snapin&sub=itemswitch | {"items":["4","5"],"field":"toReplicate","value":"1"}']);
p.posts[0].cb(null, {});
check('and only the snapins are drawn again', ['dataTable', 'syncpath-snapins', 'syncpath-images'].map(id => p.tables[id].draws), [0, 1, 0]);
p.click('#createnew');
p.click('#send');
p.forms[0][1]({status: 400}, {error: 'taken'});
check('a refused create keeps the dialog and the table', [p.modals, p.tables.dataTable.draws], [['show createnewModal'], 0]);
p.click('#send');
const carried = () => p.win.sessionStorage.getItem('fog.toastsOverReload') !== null;
check('... and opens no page', [p.opened, carried()], [0, false]);
p.forms[1][1](null, {id: 9});
check('a create closes the dialog and opens a page with its message, and the table is not drawn',
    [p.modals[1], p.opened, carried(), p.tables.dataTable.draws, p.forms.length], ['hide createnewModal', 1, true, 0, 2]);
// jsdom does not say which page, so the address is read in the source.
check('the page is the edit page of the new item',
    /window\.location = '\.\.\/management\/index\.php\?node='\s*\+ Common\.node\s*\+ '&sub=edit&id='\s*\+ parseInt\(data\.id, 10\);/.test(read('fog/syncpath/fog.syncpath.list.js')), true);
[{msg: 'Created.'}, undefined].forEach((answer, i) => {
    p.click('#createnew');
    p.click('#send');
    p.forms[2 + i][1](null, answer);
    check('a create with no id in its answer draws the sync items again, and opens no page',
        [p.tables.dataTable.draws, p.opened], [1 + i, 1]);
});

// A list page that does not pass onCreate.
p = page(listMarkup, []);
p.win.eval('$.registerListPage({columns: []});');
p.click('#createnew');
p.click('#send');
p.forms[0][1](null, {id: 9});
check('without onCreate a create draws the table again', [p.modals[1], p.tables.dataTable.draws, p.opened], ['hide createnewModal', 1, 0]);

if (failed) {
    process.exit(1);
}
console.log('ok  ' + passed + ' checks passed');
NODEEOF
