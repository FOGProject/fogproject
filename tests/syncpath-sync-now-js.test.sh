#!/bin/bash
#
# Storage Sync -> Overview in the browser: Sync now (#3848, #3864).
#
# THE RISK. Start makes a service replace files on storage nodes. It must send
# only the nodes that the user selected, and the plan that the user saw. The
# pane asks the server every 5 seconds while a copy runs: it must stop when the
# copy ends, and never have two requests at once.
#
# This EXECUTES fog.syncpath.overview.js, the shared fog.overview.js and the
# real $.escapeHtml of fog.common.js on a jsdom page with the real jQuery. The
# test records each request and each interval, and answers a request when it
# wants to. The dialog and the form post are stand-ins.
#
#  - the poll: every 5 seconds while a row of the item runs, else every 10
#    minutes, never while a request runs, and never without the pane. A network
#    or server error does not end it, and a refusal ends the fast one;
#  - the selection changes, or a filter, while a request runs: the old answer
#    changes nothing;
#  - the dialog: no node is selected at the start, the checkbox in the header,
#    Start, the nodes that are not offered, and the text about a source that is
#    not selected;
#  - Start sends item, path and nodes, once. A newer answer of the poll does not
#    change what an open dialog sends;
#  - a 409 loads the list, the pane and the dialog again, with no node selected,
#    and not from a request that was sent before it;
#  - Try again opens the dialog with only that node selected;
#  - a name and a message with < and with $& are text;
#  - a user who may only view has the results, and nothing to click.
#
# Needs node and jsdom (tests/lib/find-jsdom.js). With one of them missing the
# test FAILS if CI is set, and prints SKIP otherwise.
#
# Usage: bash tests/syncpath-sync-now-js.test.sh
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
const from = common.indexOf('$.escapeHtml = function(');
const escapeHtml = common.slice(from, common.indexOf('\n}\n', from) + 3)
    + common.slice(common.indexOf('$.apiErrorText = '), common.indexOf('$.notifyFromAPI = '));
const attr = value => JSON.stringify(value).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;');

// The texts of overviewPane() and of _syncNowModal().
const i18n = {
    master: 'Master', member: 'Member', noRows: 'None.', states: {insync: 'In sync'}, notChecked: 'Not checked', cycle: '%s', noCycle: '-',
    syncNow: {waiting: 'Waiting', copying: 'Copying', checking: 'Checking', done: 'Done', failed: 'Failed'},
    waitsFor: 'Waiting for the sync service of %s.', lastSign: 'Last sign: %s', tryAgain: 'Try again'
};
const syncText = {follows: '%1$s gets the files that %2$s has now.', noNodes: 'No node.', selectOne: 'Select %s'};
const modal = '<div id="syncpath-syncnow-modal"><div id="syncpath-syncnow" data-i18n="' + attr(syncText) + '">'
    + '<strong id="syncpath-syncnow-name"></strong><code id="syncpath-syncnow-path"></code>'
    + '<table id="syncpath-syncnow-nodes"><thead><tr><th><input type="checkbox" id="syncpath-syncnow-all"></th></tr></thead><tbody></tbody></table>'
    + '<div id="syncpath-syncnow-refused" hidden><ul></ul></div><p id="syncpath-syncnow-replicate" hidden></p>'
    + '<ul id="syncpath-syncnow-follows"></ul><p id="syncpath-syncnow-error"></p></div>'
    + '<button id="syncpath-syncnow-start" disabled></button></div>';
const markup = dialog => '<div id="syncpath-overview" data-node="syncpath" data-list-sub="getOverviewSyncItems" data-items-key="items" data-badge-key="problems"'
    + ' data-id-param="item" data-default-kind="syncpath" data-selected="0" data-i18n="' + attr({noItems: 'None.', more: '%d', loadFail: 'Unable.'}) + '">'
    + '<select id="syncpath-overview-filter-group" data-filter-name="group"><option value="0">All</option><option value="2">Branch</option></select>'
    + '<select id="syncpath-overview-filter-storagenode" data-filter-name="storagenode"><option value="0">All</option></select>'
    + '<input type="search" id="syncpath-overview-search"><div id="syncpath-overview-list"></div><p id="syncpath-overview-more"></p>'
    + '<div id="syncpath-overview-pane"></div></div>' + (dialog ? modal : '');
const pane = (id, kind) => '<div id="syncpath-overview-settings" data-item-id="' + id + '" data-kind="' + kind + '" data-name="n"></div>'
    + '<div id="syncpath-overview-card" data-item-id="' + id + '" data-kind="' + kind + '" data-i18n="' + attr(i18n) + '">'
    + '<table id="syncpath-overview-nodes"><tbody></tbody></table><button id="syncpath-overview-syncnow" disabled></button></div>';
const items = [
    {id: 2, kind: 'syncpath', name: 'Sync item: tools', problems: 0, badgeClass: 'text-bg-warning'},
    {id: 3, kind: 'syncpath', name: 'Sync item: hand', problems: 0, badgeClass: 'text-bg-warning'}
];

// A(1) is the source of B(2), of D(4) and of the place "C, C2" (3 and 6). D is
// the source of E(5). F cannot be selected.
const plan = more => Object.assign({
    name: 'Tools <b>', path: 'tools/<i>', replicate: true,
    nodes: [
        {id: 4, ids: [4], name: 'D $& <u>', group: 'Branch', source: 1, sourceName: 'A', state: '', lastChange: ''},
        {id: 5, ids: [5], name: 'E', group: 'Branch', source: 4, sourceName: 'D $& <u>', state: 'insync', lastChange: ''},
        {id: 2, ids: [2], name: 'B %2$s', group: 'Default', source: 1, sourceName: 'A', state: '', lastChange: ''},
        {id: 3, ids: [3, 6], name: 'C, C2', group: 'Default', source: 1, sourceName: 'A', state: '', lastChange: ''}
    ],
    refused: [{name: 'F <s>', reason: 'The node is <s>disabled</s>.'}]
}, more);
const row = (id, name, syncNow) => Object.assign(
    {id: id, name: name, group: 'Default', master: false, state: 'insync', lastCheck: 'c', lastChange: 'h', message: ''},
    syncNow ? {syncNow: Object.assign({state: 'done', active: false, time: '10:00', by: 'ann', message: '', source: 'A', lastSign: ''}, syncNow)} : {}
);
const data = (rows, more) => Object.assign(
    {cycle: '', total: 1, insync: 1, problems: 0, lastCopy: '', rows: rows, active: rows.some(r => r.syncNow && r.syncNow.active), plan: plan()}, more
);
const idle = () => data([row(2, 'B')]);
const busy = more => data([row(2, 'B', Object.assign({state: 'copying', active: true}, more))]);

/** A page with the scripts. p.gets and p.posts hold the requests. */
function page(dialog) {
    const dom = new jsdom.JSDOM('<!doctype html><body>' + markup(dialog) + '</body>', {
        runScripts: 'outside-only',
        url: 'https://fog.example/fog/management/index.php?node=syncpath&sub=overview'
    });
    const win = dom.window;
    const p = {win: win, gets: [], posts: [], modals: [], intervals: [], pool: []};
    win.setInterval = (fn, ms) => p.intervals.push({fn: fn, ms: ms});
    win.eval(read('jquery.min.js'));
    const $ = win.$;
    // As jQuery: abort() ends a request, and an own complete option takes the
    // place of the one of fog.common.js, which takes the request out of its pool.
    $.ajax = o => {
        const xhr = {o: o, over: false, status: 0, abort: () => { xhr.fail(0); }};
        xhr.fail = status => { xhr.status = status; xhr.end(() => o.error && o.error(xhr)); };
        xhr.ok = d => { xhr.status = 200; xhr.end(() => o.success(d, 'success', xhr)); };
        xhr.end = call => {
            if (xhr.over) {
                return;
            }
            xhr.over = true;
            call();
            (o.complete || (() => { p.pool.splice(p.pool.indexOf(xhr), 1); }))(xhr);
        };
        p.gets.push(xhr);
        p.pool.push(xhr);
        return xhr;
    };
    $.apiCall = (method, url, sent, cb) => { p.posts.push({method: method, url: url.replace('../management/index.php?', ''), data: sent, cb: cb}); };
    $.hideModal = m => { p.modals.push('hide ' + $(m).attr('id')); };
    $.fn.modal = function(what) { p.modals.push(what + ' ' + this.attr('id')); return this; };
    $.fn.registerModal = $.fn.processForm = () => {};
    $.fn.select2 = function() { return this; };
    $.registerCreateModal = $.itemSwitch = () => {};
    $.overviewListCount = () => {};
    win.eval(escapeHtml);
    ['fog/fog.overview.js', 'fog/syncpath/fog.syncpath.overview.js'].forEach(file => win.eval(read(file)));
    p.$ = $;
    // click(), as a user: a disabled button does nothing.
    p.click = sel => win.document.querySelector(sel).click();
    p.waiting = sub => p.gets.filter(x => !x.over && new RegExp('sub=' + sub + '(&|$)').test(x.o.url));
    p.answer = (sub, what) => {
        const x = p.waiting(sub)[0];
        typeof what === 'number' ? x.fail(what) : x.ok(what);
    };
    // Runs each interval of that time once.
    p.tick = ms => { p.intervals.filter(i => i.ms === ms).forEach(i => i.fn()); };
    p.polls = () => p.waiting('getOverview').length;
    p.pick = id => p.click('#syncpath-overview-list a[data-id="' + id + '"]');
    p.open = (id, what) => {
        p.pick(id);
        p.answer('overviewPane', pane(id, 'syncpath'));
        p.answer('getOverview', what);
    };
    p.cells = () => [...win.document.querySelectorAll('#syncpath-overview-nodes tbody tr')].map(tr => tr.cells[tr.cells.length - 1].textContent);
    p.boxes = () => [...win.document.querySelectorAll('#syncpath-syncnow-nodes tbody input')].map(box => box.value + ':' + box.checked);
    p.box = id => p.click('#syncpath-syncnow-nodes tbody input[value="' + id + '"]');
    p.all = () => { const box = win.document.querySelector('#syncpath-syncnow-all'); return [box.checked, box.indeterminate]; };
    p.off = () => win.document.querySelector('#syncpath-syncnow-start').disabled;
    p.follows = () => [...win.document.querySelectorAll('#syncpath-syncnow-follows li')].map(li => li.textContent);
    p.error = () => $('#syncpath-syncnow-error').text();
    p.answer('getOverviewSyncItems', {items: items, more: false});
    return p;
}
/** The Overview with item 2 open, and what the pane got. */
function opened(what, dialog) {
    const p = page(dialog !== false);
    p.open(2, what);
    return p;
}

// ----- the poll

let p = opened(idle());
check('the times of the polls of the pane', p.intervals.map(i => i.ms).filter(ms => ms === 5000 || ms === 600000).sort(), [5000, 600000]);
p.tick(5000);
check('no request: no fast poll', p.polls(), 0);
p.tick(600000);
check('... and the poll of 10 minutes as before', p.polls(), 1);
p.tick(600000);
check('no second request while one runs', p.polls(), 1);
p.answer('getOverview', busy());
p.tick(5000);
check('a row runs: the poll every 5 seconds', [p.polls(), p.waiting('getOverview')[0].o.data], [1, {item: 2, kind: 'syncpath'}]);
p.tick(5000);
p.tick(5000);
check('5 seconds later the answer is not there: no second request', p.polls(), 1);
p.answer('getOverview', 500);
p.tick(5000);
check('after an error the poll goes on', p.polls(), 1);
p.answer('getOverview', idle());
p.tick(5000);
check('no row runs any more: the fast poll ends', p.polls(), 0);
check('a request that ended is not in the pool of the page any more', p.pool.length, 0);
p.tick(600000);
p.answer('getOverview', busy());
p.$('#syncpath-overview-pane').empty();
p.tick(5000);
p.tick(600000);
check('no pane: no request', p.polls(), 0);

p = opened(idle());
p.tick(600000);
check('a request has a time limit, so one with no answer does not stop the poll', p.waiting('getOverview')[0].o.timeout > 0, true);

p = opened(busy());
p.tick(5000);
p.answer('getOverview', 404);
check('the item is gone: the list and the pane load again', [p.waiting('getOverviewSyncItems').length, p.waiting('overviewPane').length], [1, 1]);

p = opened(busy());
p.tick(5000);
p.answer('getOverview', 403);
p.tick(5000);
check('refused: the fast poll ends', p.polls(), 0);
p.tick(600000);
check('... and the poll of 10 minutes goes on', p.polls(), 1);

// ----- the same answer again

p = opened(data([row(2, 'B', {state: 'failed'}), row(3, 'C', {state: 'copying', active: true})]));
const again = p.win.document.querySelector('.syncpath-syncnow-again');
p.tick(5000);
p.answer('getOverview', data([row(2, 'B', {state: 'failed'}), row(3, 'C', {state: 'copying', active: true})]));
check('the same answer does not draw the table again, so the focus stays', p.win.document.contains(again), true);
p.tick(5000);
p.answer('getOverview', idle());
check('another answer does', p.win.document.contains(again), false);

// ----- the selection and the filters change while a request runs

p = opened(busy());
p.tick(5000);
const old = p.waiting('getOverview')[0];
p.pick(3);
old.ok(busy({message: 'old'}));
check('an answer for the item that the user left is dropped', p.cells(), ['Copying 10:00 · ann']);
p.answer('overviewPane', pane(3, 'syncpath'));
check('the new item is asked for', p.waiting('getOverview').map(x => x.o.data.item), [3]);
p.answer('getOverview', idle());
p.tick(5000);
check('the new item has no row that runs: no fast poll', p.polls(), 0);

p = opened(busy());
p.tick(5000);
const late = p.waiting('getOverview')[0];
p.pick(3);
p.answer('overviewPane', pane(3, 'syncpath'));
check('the request that runs for the old item does not hold up the new one', [late.over, p.waiting('getOverview').map(x => x.o.data.item)], [true, [3]]);

p = opened(busy());
p.tick(5000);
const unfiltered = p.waiting('getOverview')[0];
p.$('#syncpath-overview-filter-group').val('2').trigger('change');
p.answer('overviewPane', pane(2, 'syncpath'));
check('a filter changes while a request runs: a new request with it', [unfiltered.over, p.waiting('getOverview').map(x => x.o.data)], [true, [{item: 2, kind: 'syncpath', group: 2}]]);

// ----- the results

p = opened(data([
    row(2, 'B', {state: 'waiting', active: true, source: 'A $& <b>'}), row(3, 'C', {state: 'checking', active: true, lastSign: '09:50'}),
    row(4, 'D', {state: 'done', message: 'All <b>files</b> are the same.'}), row(5, 'E', {state: 'failed', message: 'x', by: '<i>'}), row(6, 'F')
]));
check('each state, and a name and a message are text', p.cells(), [
    'Waiting 10:00 · annWaiting for the sync service of A $& <b>.', 'Checking 10:00 · annLast sign: 09:50',
    'Done 10:00 · annAll <b>files</b> are the same.', 'Failed 10:00 · <i>xTry again', ''
]);
check('the badges', [...p.win.document.querySelectorAll('#syncpath-overview-nodes td:last-child .badge')].map(b => b.className.replace('badge text-bg-', '')), ['secondary', 'info', 'success', 'danger']);
check('Try again is a small button', p.win.document.querySelector('.syncpath-syncnow-again').className.includes('btn btn-secondary btn-sm'), true);
p = opened(data([]));
check('no row: the text goes over all 7 columns', p.win.document.querySelector('#syncpath-overview-nodes td').colSpan, 7);

// ----- a user who may only view

p = opened(data([row(2, 'B', {state: 'failed', message: 'x'})], {plan: undefined}), false);
check('view only: the result, and no Try again', p.cells(), ['Failed 10:00 · annx']);
check('... and the button is off', p.$('#syncpath-overview-syncnow').prop('disabled'), true);
p.$('#syncpath-overview-syncnow').prop('disabled', false);
p.click('#syncpath-overview-syncnow');
check('... and with no plan it opens nothing', p.modals, []);

// ----- the dialog

p = opened(idle());
p.click('#syncpath-overview-syncnow');
check('the dialog opens', p.modals, ['show syncpath-syncnow-modal']);
check('no node is selected, and Start is off', [p.boxes(), p.all(), p.off()], [['4:false', '5:false', '2:false', '3:false'], [false, false], true]);
check('the name and the folder are text', [p.$('#syncpath-syncnow-name').text(), p.$('#syncpath-syncnow-path').text(), p.$('#syncpath-syncnow b, #syncpath-syncnow i').length], ['Tools <b>', 'tools/<i>', 0]);
check('a line of the table', [...p.win.document.querySelector('#syncpath-syncnow-nodes tbody tr').cells].map(td => td.textContent), ['', 'D $& <u>', 'Branch', 'A', 'Not checked']);
check('the checkbox has the name of its node', p.win.document.querySelector('#syncpath-syncnow-nodes tbody input').getAttribute('aria-label'), 'Select D $& <u>');
check('the nodes that are not offered, with the reason', [p.$('#syncpath-syncnow-refused').prop('hidden'), p.$('#syncpath-syncnow-refused li').map((i, li) => li.textContent).get()], [false, ['F <s>: The node is <s>disabled</s>.']]);
check('Replicate on: the text about the schedule', p.$('#syncpath-syncnow-replicate').prop('hidden'), false);
p.click('#syncpath-syncnow-start');
check('Start with no node sends nothing', p.posts.length, 0);

p.box(5);
check('one node: Start is on, and the source that is not selected is named', [p.off(), p.all(), p.follows()], [false, [false, true], ['E gets the files that D $& <u> has now.']]);
p.box(2);
check('a name with a place in it stays as it is', p.follows(), ['E gets the files that D $& <u> has now.', 'B %2$s gets the files that A has now.']);
p.box(4);
check('the source is selected too: E is not named', p.follows(), ['D $& <u> gets the files that A has now.', 'B %2$s gets the files that A has now.']);
p.box(3);
check('all are selected: the checkbox in the header is on', p.all(), [true, false]);
p.click('#syncpath-syncnow-all');
check('it clears all of them', [p.boxes(), p.off(), p.follows()], [['4:false', '5:false', '2:false', '3:false'], true, []]);
p.click('#syncpath-syncnow-all');
check('and selects all of them', [p.boxes(), p.off()], [['4:true', '5:true', '2:true', '3:true'], false]);
p.box(4);
p.box(3);

// The poll brings another plan while the dialog is open.
p.tick(600000);
p.answer('getOverview', data([row(2, 'B')], {plan: plan({path: 'other', nodes: plan().nodes.map(n => Object.assign(n, {source: 9}))})}));
check('a new answer of the poll does not change the open dialog', [p.boxes(), p.$('#syncpath-syncnow-path').text()], [['4:false', '5:true', '2:true', '3:false'], 'tools/<i>']);
p.click('#syncpath-syncnow-start');
check('Start sends the selected nodes, each with the source that the dialog shows', p.posts.map(o => [o.method, o.url, o.data]),
    [['post', 'node=syncpath&sub=syncnow', {item: 2, path: 'tools/<i>', nodes: {2: 1, 5: 4}}]]);
check('Start is off while the request runs', p.off(), true);
p.click('#syncpath-syncnow-start');
p.box(3);
p.click('#syncpath-syncnow-start');
check('a second click sends nothing, also after another node is selected', [p.posts.length, p.off()], [1, true]);
p.tick(600000);
const before = p.waiting('getOverview')[0];
p.posts[0].cb(null, {msg: 'ok'});
check('taken: the dialog closes, and the pane asks for the results now, not with an older request',
    [p.modals[1], before.over, p.polls()], ['hide syncpath-syncnow-modal', true, 1]);
p.answer('getOverview', busy());
p.tick(5000);
check('and the fast poll starts', p.polls(), 1);

p = opened(data([], {plan: plan({replicate: false, nodes: [], refused: []})}));
p.click('#syncpath-overview-syncnow');
check('no target at all: a text, and Start and the checkbox in the header are off',
    [p.$('#syncpath-syncnow-nodes tbody').text(), p.off(), p.$('#syncpath-syncnow-all').prop('disabled'), p.$('#syncpath-syncnow-refused').prop('hidden')], ['No node.', true, true, true]);
check('Replicate off: no text about the schedule', p.$('#syncpath-syncnow-replicate').prop('hidden'), true);

p = opened(idle());
p.click('#syncpath-overview-syncnow');
p.box(2);
p.click('#syncpath-syncnow-start');
p.posts[0].cb(null, {msg: 'ok'});
p.answer('getOverview', 500);
p.tick(5000);
check('taken, and the request for the results fails: the fast poll starts all the same', p.polls(), 1);

// Cancel while the request runs, and another item.
p = opened(idle());
p.click('#syncpath-overview-syncnow');
p.box(2);
p.click('#syncpath-syncnow-start');
p.open(3, idle());
p.posts[0].cb(null, {msg: 'ok'});
check('the user left the item while the request ran: the pane stays on the new item', p.waiting('getOverview').map(x => x.o.data.item), [3]);
p.answer('getOverview', idle());
p.tick(5000);
check('... which has no fast poll', p.polls(), 0);

// ----- a refusal

p = opened(idle());
p.click('#syncpath-overview-syncnow');
p.box(2);
p.click('#syncpath-syncnow-start');
p.tick(600000);
const stale = p.waiting('getOverview')[0];
p.posts[0].cb({status: 409}, {error: 'It changed.'});
const ended = stale.over;
stale.ok(idle());
check('409: the answer of a request from before it does not fill the dialog', [ended, p.boxes()], [true, []]);

p = opened(idle());
p.click('#syncpath-overview-syncnow');
p.box(2);
p.click('#syncpath-syncnow-start');
p.open(3, idle());
p.posts[0].cb({status: 409}, {error: 'It changed.'});
p.answer('overviewPane', pane(3, 'syncpath'));
p.answer('getOverview', data([row(2, 'B')], {plan: plan({path: 'three'})}));
check('409 after the user left the item: the dialog does not get the plan of the new item', p.boxes(), []);
p.click('#syncpath-overview-syncnow');
check('... until it opens for that item, without the old reason', [p.$('#syncpath-syncnow-path').text(), p.boxes().length, p.error()], ['three', 4, '']);

p = opened(idle());
p.click('#syncpath-overview-syncnow');
p.box(2);
p.click('#syncpath-syncnow-start');
p.posts[0].cb({status: 409}, {error: 'It <b>changed</b>.'});
check('409: the dialog stays with the reason as text, and cannot be sent',
    [p.modals.length, p.error(), p.$('#syncpath-syncnow-error b').length, p.boxes(), p.off()], [1, 'It <b>changed</b>.', 0, [], true]);
check('... and the list and the pane load again', [p.waiting('getOverviewSyncItems').length, p.waiting('overviewPane').length], [1, 1]);
p.click('#syncpath-syncnow-start');
check('... Start sends nothing', p.posts.length, 1);
p.answer('overviewPane', pane(2, 'syncpath'));
p.answer('getOverview', data([row(2, 'B')], {plan: plan({path: 'new', nodes: plan().nodes.slice(2)})}));
check('the dialog has the new plan, with no node selected and the reason', [p.boxes(), p.off(), p.$('#syncpath-syncnow-path').text(), p.error()],
    [['2:false', '3:false'], true, 'new', 'It <b>changed</b>.']);
p.box(2);
p.click('#syncpath-syncnow-start');
check('the next Start sends the new plan, and clears the reason', [p.posts[1].data, p.error()], [{item: 2, path: 'new', nodes: {2: 1}}, '']);
p.posts[1].cb({status: 500}, {code: 'server.internal', error: 'No database.', instance: 'urn:fog:request:ab12ab12ab12ab12ab12ab12ab12ab12'});
check('another error keeps the selection, and Start is on again', [p.boxes(), p.off(), p.error()], [['2:true', '3:false'], false, 'No database.\nReference: ab12ab12ab12ab12ab12ab12ab12ab12']);
p.answer('getOverview', busy());
p.tick(5000);
check('... and the pane loads again, for a request that was taken before its answer was lost', [p.cells(), p.polls(), p.boxes()], [['Copying 10:00 · ann'], 1, ['2:true', '3:false']]);

p = opened(idle());
p.click('#syncpath-overview-syncnow');
p.box(2);
p.click('#syncpath-syncnow-start');
p.click('#syncpath-overview-syncnow');
check('the dialog opens again while a request runs: nothing is selected', [p.boxes()[2], p.off()], ['2:false', true]);
p.box(5);
p.posts[0].cb(null, {});
check('the old answer does not close it', [p.modals.filter(m => m.startsWith('hide')), p.boxes()[1]], [[], '5:true']);

// ----- Try again

p = opened(data([row(2, 'B', {state: 'failed'}), row(6, 'C2', {state: 'failed'}), row(8, 'Z', {state: 'failed'})]));
const tryAgain = n => p.win.document.querySelectorAll('.syncpath-syncnow-again')[n].click();
tryAgain(0);
check('Try again opens the dialog with only that node, and sends nothing', [p.modals, p.boxes(), p.off(), p.posts.length],
    [['show syncpath-syncnow-modal'], ['4:false', '5:false', '2:true', '3:false'], false, 0]);
tryAgain(1);
check('the second record of a place selects the entry of the place', p.boxes(), ['4:false', '5:false', '2:false', '3:true']);
tryAgain(2);
check('a node that is not offered any more: nothing is selected', [p.boxes(), p.off()], [['4:false', '5:false', '2:false', '3:false'], true]);

if (failed) {
    process.exit(1);
}
console.log('ok  ' + passed + ' checks passed');
NODEEOF
