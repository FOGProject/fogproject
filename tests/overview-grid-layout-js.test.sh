#!/bin/bash
#
# The grids of the Overview pages and of Task Logs in the browser (#3745).
#
# THE RISK. Faults that no PHP test can see:
#  - "Column search" makes a paged grid wider than its card, and the page
#    scrolls sideways;
#  - a quick group change draws a late answer into a table that DataTables has
#    already taken off its list, and rowCallback throws;
#  - one long report in Task Logs folds every column but Time;
#  - a list of a pane does not follow the view mode, loses its start height on
#    a resize, or goes to its top on each poll (#4299).
#
# This EXECUTES the real DataTables bundle, fog.common.js, fog.overview.js,
# fog.group.overview.js and buildLogs() on jsdom pages. The requests are
# recorded and answered by the test. jsdom has no layout, so offsetWidth is a
# model: a container has a fixed width, and a measured cell is as wide as the
# longest text of its column, up to its max-width. Responsive decides the rest.
#
# Needs node and jsdom (tests/lib/find-jsdom.js). With one of them missing the
# test FAILS if CI is set, and prints SKIP otherwise.
#
# Usage: bash tests/overview-grid-layout-js.test.sh [management directory]
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u

ROOT="$(cd "$(dirname "$0")/.." && pwd)"

if ! command -v node >/dev/null 2>&1; then
    [ -n "${CI:-}" ] && { echo "FAIL: node is not installed"; exit 1; }
    echo "SKIP: node is not installed"
    exit 0
fi

node - "$ROOT" "${1:-$ROOT/packages/web/management}" <<'NODEEOF'
'use strict';

const fs = require('fs');
const path = require('path');
const [root, management] = process.argv.slice(2);
const js = path.join(management, 'js');
const jsdom = require(path.join(root, 'tests/lib/find-jsdom.js'))(root);
if (!jsdom) {
    console.log((process.env.CI ? 'FAIL' : 'SKIP') + ': jsdom was not found (set FOG_JSDOM_PATH, or npm install jsdom)');
    process.exit(process.env.CI ? 1 : 0);
}

let failed = 0;
function check(name, got, want) {
    const ok = JSON.stringify(got) === JSON.stringify(want);
    console.log((ok ? 'PASS: ' : 'FAIL: ') + name);
    if (!ok) {
        failed++;
        console.log('      got  ' + JSON.stringify(got) + '\n      want ' + JSON.stringify(want));
    }
}
const read = file => fs.readFileSync(path.join(js, file), 'utf8');
// For a timer that is already set, and between two looks at a condition.
const sleep = ms => new Promise(done => setTimeout(done, ms));
// Waits for a condition, not for a time: the suite runs beside other tests.
async function until(what, ready) {
    for (const end = Date.now() + 30000; !ready(); await sleep(5)) {
        if (Date.now() > end) {
            throw new Error('timeout: ' + what);
        }
    }
}

// A page with the real scripts. answer(url) gives the reply of a request, or
// null to hold it in w.held. containerWidth is the width of every grid. mode is
// the view mode of the server.
async function page(body, containerWidth, answer, mode) {
    const w = new jsdom.JSDOM(
        '<!doctype html><body><input type="hidden" id="scrollMode" value="' + mode + '">'
        + '<input type="hidden" id="pageLength" value="10">' + body + '</body>',
        {
            runScripts: 'outside-only',
            pretendToBeVisual: true,
            url: 'http://localhost/fog/management/index.php?node=group&sub=overview'
        }
    ).window;
    w.errors = [];
    w.addEventListener('error', e => w.errors.push(String(e.message)));
    w.held = [];
    w.measured = [];
    Object.defineProperty(w.HTMLElement.prototype, 'offsetWidth', {get() {
        if (this.classList.contains('dt-container')) {
            return containerWidth;
        }
        // The empty first row of the copy that Responsive measures.
        if (!this.matches('tbody > tr:first-child > td')) {
            return 100;
        }
        const copy = this.closest('table');
        w.measured.push({
            boxes: copy.querySelectorAll('.fog-colsearch').length,
            width: copy.style.getPropertyPriority('width')
        });
        const at = this.cellIndex;
        return Math.max(...[...copy.rows].map(row => {
            const cell = row.cells[at];
            const cap = cell && parseFloat(cell.style.maxWidth) * 16;
            const need = cell ? cell.textContent.trim().length * 8 + 16 : 0;
            return cap ? Math.min(cap, need) : need;
        }));
    }});
    w.eval(read('jquery.min.js'));
    w.Pace = {track: fn => fn(), ignore: fn => fn(), on() {}, restart() {}};
    w.ResizeObserver = class {observe() {}};
    w.HTMLElement.prototype.scrollTo = () => {};
    w.jQuery.fn.tooltip = function() { return this; };
    w.jQuery.ajax = function(options) {
        const xhr = {
            readyState: 1,
            status: 200,
            abort() {},
            reply(data) {
                xhr.readyState = 4;
                if (options.success) {
                    options.success.call(options, data, 'success', xhr);
                }
            }
        };
        const url = String(options.url);
        const data = answer(url);
        if (data === null) {
            w.held.push({url, options, reply: xhr.reply});
        } else {
            setTimeout(() => xhr.reply(data), 0);
        }
        return xhr;
    };
    for (const file of ['moment.min.js', 'datatables.min.js', 'dataTables.dateTime.min.js',
        'fog/fog.common.js', 'fog/fog.overview.js']) {
        w.eval(read(file));
    }
    await new Promise(done => w.jQuery(done));
    w.errors.length = 0;
    return w;
}

// Answers a held request, as the browser does. A throw is the script error.
function reply(w, request, rows, types) {
    try {
        request.reply({
            draw: request.options.data.draw,
            recordsTotal: rows.length,
            recordsFiltered: rows.length,
            data: rows,
            _searchtypes: types
        });
    } catch (e) {
        w.errors.push(e.message);
    }
}

const shown = table => table.columns().header().toArray()
    .filter(th => th.isConnected && th.style.display !== 'none')
    .map(th => th.textContent.trim());

const hosts = ['Host', 'Primary MAC', 'IP', 'Online', 'Image', 'Current Task', 'Last Deploy', 'Disk health'];
const recent = ['Time', 'Host', 'Task', 'Image', 'State'];
const head = names => '<thead><tr>' + names.map(name => '<th>' + name + '</th>').join('') + '</tr></thead><tbody></tbody>';
const pane = id => '<div id="group-overview-card" data-group-id="' + id + '" data-i18n="{}">'
    + '<table id="group-overview-hosts">' + head(hosts) + '</table>'
    + '<table id="group-overview-recent">' + head(recent) + '</table></div>';
const member = id => ({
    id: id, name: 'host-of-group-' + id, mac: '52:54:00:aa:bb:01', ip: '10.0.0.1', ping: 'Online',
    pingKey: 'online', image: 'Win', task: null, deployed: '2026-12-20 10:11:12',
    deployed__display: '12/20/2026 10:11', disk: '', diskKey: ''
});
const run = id => ({
    id: id, time: '2026-12-20 10:11:12', time__display: '12/20/2026 10:11', host: 'host-of-group-' + id,
    type: 'Deploy', image: 'Win', state: 'Complete'
});
const gridRequests = w => w.held.filter(r => /Grid&/.test(r.url));
const memberTypes = {name: 'string', mac: 'string', ip: 'string', ping: 'string', image: 'string',
    task: 'string', deployed: 'date', disk: 'string'};

async function groupPage(containerWidth, mode) {
    const w = await page(
        '<div id="groups-overview" data-node="group" data-list-sub="getOverviewGroups"'
        + ' data-items-key="groups" data-badge-key="n" data-selected="1" data-i18n="{}">'
        + '<div id="groups-overview-list"></div><div class="card"><div class="card-body">'
        + '<div id="groups-overview-pane"></div></div></div></div>',
        containerWidth,
        url => {
            if (url.includes('/userpref/')) {
                return {value: ''};
            }
            if (url.includes('sub=getOverviewGroups')) {
                return {groups: [1, 2, 3].map(id => ({id: id, name: 'Group ' + id, n: 1}))};
            }
            if (url.includes('sub=overviewPane')) {
                return pane(/&id=(\d+)/.exec(url)[1]);
            }
            if (/sub=getOverview&/.test(url)) {
                return {members: 1, images: [], profiles: [], agents: {}, queued: 0, running: 0};
            }
            return null;
        },
        mode
    );
    w.eval(read('fog/group/fog.group.overview.js'));
    await until('the group list', () => w.jQuery('#groups-overview-list a').length === 3);
    await until('the grids of the first group', () => gridRequests(w).length === 2);
    return w;
}

(async () => {
    let w;
    // The page bars, the length menus and the scroll boxes of a page.
    const parts = () => ['.dt-paging', '.dt-length', '.dt-scroll-body'].map(sel => w.jQuery(sel).length);
    for (const mode of ['infinite', 'paged']) {
        // ---- a quick group change, with the grid answers held ----
        w = await groupPage(2000, mode);
        for (const id of [2, 3]) {
            w.jQuery('#groups-overview-list a[data-id="' + id + '"]').trigger('click');
            await until('the grids of group ' + id, () => gridRequests(w).length === id * 2);
        }
        for (const request of gridRequests(w)) {
            const id = Number(/&id=(\d+)/.exec(request.url)[1]);
            reply(w, request, [request.url.includes('MemberGrid') ? member(id) : run(id)]);
            // destroyGrid() takes the old grid down in a timer after its answer.
            await sleep(0);
        }
        await sleep(0);
        check(mode + ': a late answer for a replaced grid raises no error', w.errors, []);
        check(mode + ': the last group shows its own rows',
            ['hosts', 'recent'].map(name => /host-of-group-\d/.exec(w.jQuery('#group-overview-' + name + ' tbody').text())[0]),
            ['host-of-group-3', 'host-of-group-3']);
        check(mode + ': the date format is painted on those rows',
            w.jQuery('#group-overview-recent tbody td').first().text(), '12/20/2026 10:11');
        check(mode + ': the replaced grids are gone', w.jQuery.fn.dataTable.settings.length, 2);
        check(mode + ': both lists of the pane follow the view mode', parts(), mode === 'paged' ? [2, 2, 0] : [0, 0, 2]);

        // ---- a poll keeps the place in the list, and says when it is done ----
        const hostsGrid = w.jQuery('#group-overview-hosts').DataTable();
        const asked = gridRequests(w).length;
        const box = w.jQuery('.dt-scroll-body')[0];
        let done = 0;
        if (box) {
            box.scrollTop = 120;
        }
        w.jQuery.fogOverview.reloadGrid(hostsGrid, () => done++);
        check(mode + ': a poll sends one request, and is not done yet', [gridRequests(w).length - asked, done], [1, 0]);
        reply(w, gridRequests(w)[asked], [Object.assign(member(3), {
            name: 'new-name', task: {type: 'Deploy', state: 'In-Progress', progress: 42}
        })]);
        check(mode + ': its answer is drawn, and ends it one time',
            [w.jQuery('#group-overview-hosts tbody td').first().text(), done], ['new-name', 1]);
        // A bar on a line of its own makes the row higher than the others,
        // and infinite scroll needs one height.
        const cell = w.jQuery('#group-overview-hosts tbody td').eq(5);
        check(mode + ': a running task has its bar on the line of its text, ahead of it',
            [cell.children().first().is('.progress.fog-task-progress'), cell.text()], [true, '42%Deploy (In-Progress)']);
        hostsGrid.draw('page');
        reply(w, gridRequests(w)[asked + 1], [member(3)]);
        check(mode + ': the draw after it does not end it again', done, 1);

        // ---- two lists in one pane keep their start height on a resize ----
        if (box) {
            check('a poll does not move the list to its top', box.scrollTop, 120);
            const heights = () => w.jQuery('.dt-scroll-body').toArray().map(node => node.style.maxHeight);
            check('both lists start at 40vh', heights(), ['40vh', '40vh']);
            // jsdom shows nothing, so jQuery takes each box for a hidden one.
            w.jQuery('.dt-scroll-body').each((i, node) => { node.getClientRects = () => [1]; });
            const size = w.fogSizeScroller, sized = [];
            w.fogSizeScroller = (dt, release) => { sized.push(dt.table().node().id); return size(dt, release); };
            w.dispatchEvent(new w.Event('resize'));
            await until('the resize pass', () => sized.length >= 2);
            check('and keep it after a resize of the window', heights(), ['40vh', '40vh']);
        }
        check(mode + ': no script error', w.errors, []);
        w.close();
    }

    // ---- a caller can give its own height ----
    w = await page('<table id="own">' + head(['Host']) + '</table>', 2000,
        url => url.includes('/userpref/') ? {value: ''} : {draw: 1, recordsTotal: 0, recordsFiltered: 0, data: []}, 'infinite');
    const own = w.jQuery.fogOverview.registerGrid('#own', 'host', 'x', null, {scrollHeight: '20vh', columns: [{data: 'name'}]});
    check('a caller can give its own height', own.init().scrollY, '20vh');
    w.close();

    // ---- the offline hosts, hidden while host lookup is off ----
    const card = (id, names) => '<div class="card"><div class="card-body"><table id="' + id + '">' + head(names) + '</table></div></div>';
    let ping = false;
    w = await page('<div id="host-overview" data-i18n="{}">' + card('host-overview-offline', ['Host', 'IP', 'Last Seen'])
        + card('host-overview-agent-hosts', ['Host', 'Version', 'Update State'])
        + '<button id="host-overview-agents-refresh"></button></div>', 2000, url => {
        if (url.includes('/userpref/')) {
            return {value: ''};
        }
        return /sub=getOverview$/.test(url) ? {hosts: 1, pingActive: ping, agents: {}}
            : {draw: 1, recordsTotal: 0, recordsFiltered: 0, data: []};
    }, 'infinite');
    let passes = 0;
    w.fogAdjustAllTables = () => passes++;
    w.eval(read('fog/host/fog.host.overview.js'));
    const offline = w.jQuery('#host-overview-offline').closest('.card-body');
    await until('the card is hidden', () => offline.hasClass('d-none'));
    check('a list that is hidden is not laid out', passes, 0);
    ping = true;
    w.jQuery('#host-overview-agents-refresh').trigger('click');
    await until('the card is shown', () => !offline.hasClass('d-none'));
    check('and it is when the page shows it', passes, 1);
    w.jQuery('#host-overview-agents-refresh').prop('disabled', false).trigger('click');
    await sleep(30);
    check('but not on each poll after that', passes, 1);
    check('the host page raised no error', w.errors, []);
    w.close();

    // ---- a paged grid with Column search on, in a card too small for it ----
    w = await groupPage(500, 'paged');
    reply(w, w.held.find(r => r.url.includes('MemberGrid')), [member(1)], memberTypes);
    await until('the first fold', () => w.jQuery('#group-overview-hosts thead th.dtr-hidden').length > 0);
    const table = w.jQuery('#group-overview-hosts').DataTable();
    const box = table.table().node().parentNode;
    check('the table is in a box of its own that scrolls sideways',
        [box.className, box.querySelector('.dt-search') === null], ['table-responsive', true]);
    const folded = shown(table);
    check('Responsive folds the columns that do not fit', folded.length > 0 && folded.length < hosts.length, true);
    w.measured.length = 0;
    let adjusted = 0;
    table.on('column-sizing.dt', () => adjusted++);
    table.button('colsearch:name').trigger();
    check('the search row lays the grid out again', adjusted > 0, true);
    const open = () => w.jQuery(table.table().header()).find('.fog-colsearch-cell').get()
        .filter(cell => cell.style.display !== 'none').length;
    check('the search row folds no column', shown(table), folded);
    check('only the columns that show have a search box', open(), folded.length);
    // New rows make Responsive measure again, now with the row open.
    table.row(0).data(Object.assign(member(1), {image: 'W10'}));
    table.columns.adjust();
    check('Responsive measured the grid with the row open', w.measured.length > 0, true);
    check('and it did not count the search boxes', w.measured.some(m => m.boxes > 0), false);
    check('and no class of the table can set the width of the copy',
        w.measured.every(m => m.width === 'important'), true);
    adjusted = 0;
    table.button('colsearch:name').trigger();
    check('hiding the row lays the grid out again', adjusted > 0, true);
    check('the group grid raised no error', w.errors, []);
    w.close();

    // ---- Task Logs with one long report, 1276 px of grid (a 1600 px window) ----
    const names = ['Time', 'Host Name', 'Task Type', 'State', 'Type', 'Message', 'Recorded By'];
    w = await page('<table id="task-logs-table">' + head(names) + '</table>', 1276,
        url => url.includes('/userpref/') ? {value: ''} : null, 'infinite');
    const source = read('fog/task/fog.task.list.js');
    const from = source.indexOf('  function buildLogs(pane) {');
    const logs = () => w.held.find(r => r.url.includes('sub=getTaskLogs'));
    w.Common = {node: 'task'};
    // buildLogs() calls it: the heading of a group by Host is not under test.
    w.eval('(function($) { function nameUnregisteredGroup() {} function pauseButton() { return {text: "Pause"}; }' + source.slice(from, source.indexOf('\n  }', from) + 4)
        + '\nwindow.logs = buildLogs();})(jQuery);');
    await until('the request of Task Logs', logs);
    reply(w, logs(), [{
        id: 1, logtime: '2026-12-20 10:11:12', hostid: 1, hostname: 'lab-host', tasktypename: 'Deploy',
        taskstatename: 'In-Progress', logtype: 'error', createdBy: 'fog',
        logtext: 'Could not mount the images folder. '.repeat(20)
    }]);
    await until('the row', () => w.logs.rows().count() === 1 && w.measured.length > 0);
    // Responsive measures and folds inside this call.
    w.logs.columns.adjust();
    check('a long report leaves the other columns of Task Logs in place', shown(w.logs), names);
    check('Task Logs raised no error', w.errors, []);
    w.close();

    process.exit(failed ? 1 : 0);
})().catch(e => {
    console.log('FAIL: ' + e.stack);
    process.exit(1);
});
NODEEOF
