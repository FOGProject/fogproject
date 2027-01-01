'use strict';
// The page half of tests/version-page-updates.test.php: the version page
// markup in jsdom, with jQuery, DataTables and the real fog.common.js and
// fog.about.home.js.
//
//   node version-page-updates.js data.json repo-root
const fs = require('fs');
const [file, repo] = process.argv.slice(2);
const jsdom = require('./find-jsdom.js')(repo);
if (!jsdom) {
    console.log((process.env.CI ? 'FAIL' : 'SKIP') + ': jsdom is not installed');
    process.exit(process.env.CI ? 1 : 0);
}
const data = JSON.parse(fs.readFileSync(file, 'utf8'));
const read = name => fs.readFileSync(repo + '/packages/web/management/js/' + name, 'utf8');

let failed = 0;
function check(name, ok) {
    console.log((ok ? 'PASS: ' : 'FAIL: ') + name);
    failed += ok ? 0 : 1;
}

// The page over plain HTTP: jsdom has no navigator.clipboard and no
// execCommand, so `copied` is what the selection held when the page copied.
//
// setup: `late` keeps the answers until the test calls state.answer(channel).
// `lateLayout` keeps the saved layout, and so the first draw, until it calls
// state.layout(). `rows` replaces the FOS files. `pageLength` is the setting.
function page(catalogs, copyWorks, setup) {
    setup = setup || {};
    const w = new jsdom.JSDOM('<!doctype html><body>' + data.html
        + '<input type="hidden" id="pageLength" value="' + (setup.pageLength || 25) + '"></body>', {
        runScripts: 'outside-only',
        pretendToBeVisual: true,
        url: 'http://fog.example/fog/management/index.php?node=about&sub=home'
    }).window;
    w.eval(read('jquery.min.js'));
    w.eval(read('datatables.min.js'));
    w.Pace = {};
    w.eval(read('fog/fog.common.js'));
    const $ = w.jQuery;
    const state = {w: w, $: $, copied: [], errors: []}, late = {};
    w.addEventListener('error', event => state.errors.push(event.message));
    $.fn.dataTable.ext.errMode = 'throw';
    // More than one table waits for its layout.
    const layouts = [];
    state.layout = () => layouts.splice(0).forEach(done => done(null, ''));
    w.fogPrefStore = () => {};
    w.fogPrefFetch = (key, done) => {
        if (setup.lateLayout) {
            layouts.push(done);
        } else {
            done(null, '');
        }
    };
    state.answer = channel => late[channel]();
    if (setup.rows) {
        $('#fos-files-table').attr('data-rows', JSON.stringify(setup.rows));
    }
    w.document.execCommand = command => {
        const field = w.document.activeElement;
        state.copied.push([command, field.value.substring(field.selectionStart, field.selectionEnd)]);
        return copyWorks !== false;
    };
    $.ajax = options => {
        const request = $.Deferred();
        const catalog = options.data && options.data.fosChannel;
        if (catalog) {
            if (setup.late) {
                late[catalog] = () => request.resolve(catalogs[catalog]);
            } else if (options.data.sub === 'getKernels' && catalogs[catalog]) {
                request.resolve(catalogs[catalog]);
            } else {
                request.reject({});
            }
        } else if (/updateinfo\.php$/.test(options.url)) {
            request.resolve(data.updates);
        } else if (options.data && options.data.sub === 'getVersionInformation') {
            request.resolve({status: 'ok', versions: data.peers[options.data.id].versions});
        } else if (/kernelvers\.php$/.test(options.url)) {
            options.success.call(options.context, JSON.stringify(data.node));
        }
        return request.promise();
    };
    $.getJSON = url => $.ajax({url: url});
    w.eval(read('fog/about/fog.about.home.js'));
    state.table = $('#fos-files-table').DataTable();
    // The names of the rows that match the search, in the order of the table.
    state.names = () => state.table.rows({search: 'applied'}).data().toArray().map(row => row.name);
    return state;
}
const settle = () => new Promise(resolve => setTimeout(resolve, 0));

(async () => {
    // -------------------------------------------------------- the Copy button
    const p = page({release: data.release, latest: data.latest});
    check('the page has no Clipboard API', !p.w.navigator.clipboard && !p.w.isSecureContext);
    const buttons = p.$('#fog-update-information tbody tr button');
    check('each channel has a copy button', buttons.length === data.updates.rows.length);
    for (let i = 0; i < data.updates.rows.length; i++) {
        const row = data.updates.rows[i];
        p.$('#fog-update-command-status').text('');
        if (buttons[i]) {
            buttons[i].click();
        }
        await settle();
        check(row.channel + ': the button copies the command, over plain HTTP',
            JSON.stringify(p.copied.pop()) === JSON.stringify(['copy', row.command])
            && p.$('#fog-update-command-status').text() === 'Copied.');
    }
    p.$('#fog-update-log-copy').trigger('click');
    await settle();
    check('the update log still copies through the same helper',
        JSON.stringify(p.copied.pop()) === JSON.stringify(['copy', 'the log'])
        && p.$('#fog-update-log-copy-status').text() === 'Copied.');
    const refused = page({}, false);
    refused.$('#fog-update-information tbody tr button').first().trigger('click');
    await settle();
    check('a copy that the browser refuses says so',
        /^Could not copy/.test(refused.$('#fog-update-command-status').text()));

    // ------------------------------------------------------ the Status column
    // The headers and the cells of each row that the reader sees.
    const table = state => {
        const root = state.$('#fog-update-information table');
        return [root.find('thead th').not('.d-none').map(function() {
            return state.$(this).text();
        }).get(), root.find('tbody tr').map(function() {
            return state.$(this).children().length;
        }).get()];
    };
    check('with no status text there is no Status column', JSON.stringify(table(p))
        === JSON.stringify([['Channel', 'Available FOG version', 'Update command'], [3, 3, 3, 3]]));
    const answered = data.updates;
    data.updates = {rows: answered.rows.map((row, i) => Object.assign({}, row, {status: i === 1 ? 'No answer' : ''}))};
    const silent = page({});
    check('one status text shows the Status column for each row', JSON.stringify(table(silent))
        === JSON.stringify([['Channel', 'Available FOG version', 'Status', 'Update command'], [4, 4, 4, 4]])
        && silent.$('#fog-update-information tbody tr').eq(1).children().eq(2).text() === 'No answer');
    data.updates = answered;

    // --------------------------------------------------------- the FOS columns
    // The text of each cell of a file that the reader sees.
    const texts = (state, name) => state.$('#fog-fos-versions tbody tr').filter(function() {
        return state.$(this).children().first().children('span').first().text() === name;
    }).children().map(function() {
        return state.$(this).text();
    }).get();
    const cells = (state, name) => texts(state, name).slice(2, 5);
    const same = (label, got, want) => check(label + ': ' + JSON.stringify(got),
        JSON.stringify(got) === JSON.stringify(want));
    const is = (label, state, name, want) => same(label, cells(state, name), want);
    const release = '6.18.60Release tag: 1.8.1', latest = '6.18.65Release tag: 20261219-124953';
    is('a build is older than a release made later with the same kernel', p, 'bzImage',
        ['6.18.60Release tag: 20261201-000000', release + 'Update available', latest + 'Update available']);
    is('a release kernel is not older than its own release', p, 'bzImage32',
        [release, release, latest + 'Update available']);
    is('a release tag compares by number', p, 'bzImage32.1.8.0',
        ['6.6.40Release tag: 1.8.0', release + 'Update available', latest + 'Update available']);
    is('an unknown init says so and claims no update', p, 'init.xz',
        ['UnavailableRelease tag: Unavailable', '2026.02.3Release tag: 1.8.1', '2026.02.3Release tag: 20261219-124953']);
    is('a file of another name is not compared', p, 'bzImage_Custom',
        ['6.1.99-customRelease tag: Unavailable', 'Not a FOS release file', 'Not a FOS release file']);

    const init = '2026.02.3Release tag: ';
    const both = {release: data.release, latest: data.latest};
    const latestFirst = page(both, true, {late: true});
    latestFirst.answer('latest');
    latestFirst.answer('release');
    [p, latestFirst].forEach((state, i) => {
        is('a release init with the same Buildroot is older than a later Latest build, answer order ' + i, state,
            'init_32.xz', [init + '1.8.1', init + '1.8.1', init + '20261219-124953Update available']);
    });
    is('a release before the published one is older than both', p, 'init_32.xz.1.8.0',
        [init + '1.8.0', init + '1.8.1Update available', init + '20261219-124953Update available']);
    const earlier = JSON.parse(JSON.stringify(data.latest));
    earlier.companions.forEach(row => { row.created = 1; });
    is('a release init is not older than an earlier Latest build', page({release: data.release, latest: earlier}),
        'init_32.xz', [init + '1.8.1', init + '1.8.1', init + '20261219-124953']);

    const early = JSON.parse(JSON.stringify(data.release));
    early.data.forEach(row => { row.created = 1; });
    const newer = page({release: early, latest: Object.assign({}, data.release, {
        data: data.latest.data.map(row => Object.assign({}, row, {tag_name: '20261101-000000'}))
    })});
    is('a release made earlier, and an older Latest build, are not updates', newer, 'bzImage',
        ['6.18.60Release tag: 20261201-000000', release, '6.18.65Release tag: 20261101-000000']);

    const down = page({release: {status: 'missing', data: [], companions: []}});
    is('a release that is not published, and a catalog that does not answer', down, 'bzImage',
        ['6.18.60Release tag: 20261201-000000', 'Not published', 'Unavailable']);

    // ----------------------------------------------------------- the FOS table
    const odd = 'bzImage_<b>&lt;';
    const start = ['bzImage', 'bzImage32', 'bzImage32.1.8.0', odd, 'bzImage_Custom', 'init.xz', 'init_32.xz',
        'init_32.xz.1.8.0', 'arm_Image.prev'];
    same('the order at the start', p.names(), start);
    same('the headings', p.table.columns().header().toArray().map(th => p.$(th).text()),
        ['File', 'Role', 'Installed', 'FOS Release', 'Latest', 'Backups']);
    same('the toolbar', p.$('#fog-fos-versions .dt-buttons button').toArray().map(b => p.$(b).text().trim()),
        ['Filter', 'Saved filters', 'Column search', 'Column Visibility', 'Group by']);
    p.table.column(1).visible(false);
    same('a column can be hidden', texts(p, 'bzImage').length, 5);
    p.table.column(1).visible(true);
    same('the role', [texts(p, 'bzImage')[1], texts(p, 'init.xz')[1]], ['FOS Kernel', 'FOS Init']);

    const blocks = name => p.$(p.w.document.getElementById(name)).children().last().find('li').toArray()
        .map(li => li.innerHTML.split('<br>'));
    same('each backup is one block, the newest first', blocks('bzImage'), [
        ['bzImage.prev', '6.1.20 (fos@buildroot) #1 SMP, Unavailable'],
        ['bzImage.1.8.0', '6.6.40 (fos@buildroot) #1 SMP, 1.8.0'],
        ['bzImage.20260806-111046', '6.6.30 (fos@buildroot) #1 SMP, 20260806-111046'],
    ]);
    same('a backup with no version', blocks('init.xz'), [['init.xz.prev', 'Unavailable, Unavailable']]);
    same('a file with no backup', texts(p, 'bzImage32')[5], '\u2014No backup');
    same('a backup whose file is missing', texts(p, 'arm_Image.prev'), ['arm_Image.prev Backup', 'FOS Kernel',
        '6.12.35 (fos@buildroot) #1 SMPRelease tag: 1.7.0', '\u2014', '\u2014', '\u2014No backup']);
    same('only that row has the badge', p.$('#fos-files-table .badge').length, 1);
    same('a file name with a tag and an entity is text', [texts(p, odd)[0], p.$('#fos-files-table b').length], [odd, 0]);
    const none = page(both, true, {rows: []});
    same('the text of an empty table', none.$('#fos-files-table tbody').text(),
        'No readable FOS boot files found in the configured boot directory.');

    // --------------------------------------------------------- sort and search
    const sorted = column => {
        p.table.order([column, 'asc']).draw();
        return p.names();
    };
    same('Installed sorts by version, the unknown last', sorted(2), ['bzImage_Custom', odd, 'bzImage32.1.8.0',
        'arm_Image.prev', 'bzImage', 'bzImage32', 'init_32.xz', 'init_32.xz.1.8.0', 'init.xz']);
    const builds = ['bzImage', 'bzImage32', 'bzImage32.1.8.0', 'init.xz', 'init_32.xz', 'init_32.xz.1.8.0'];
    const others = [odd, 'bzImage_Custom', 'arm_Image.prev'];
    same('FOS Release sorts by version, no build last', sorted(3), builds.concat(others));
    same('Latest sorts by version, no build last', sorted(4), builds.concat(others));
    p.table.order([]).draw();
    [
        ['a name', 'bzImage_Cus', ['bzImage_Custom']],
        ['a name with a tag', odd, [odd]],
        ['a version', '6.1.99', ['bzImage_Custom']],
        ['a release tag', '20261201-000000', ['bzImage']],
        ['the name of a backup', 'bzImage.20260806', ['bzImage']],
    ].forEach(([label, text, want]) => {
        p.table.search(text).draw();
        same('a search finds ' + label, p.names(), want);
    });
    p.table.search('').draw();
    p.table.searchBuilder.rebuild({logic: 'AND', criteria: [
        {condition: 'contains', data: 'File', origData: 'name', type: 'string', value: ['<b>&lt;']}
    ]});
    same('the Filter button compares with the plain name', p.names(), [odd]);

    // ------------------------------------------------------- when answers come
    const want = [release + 'Update available', latest + 'Update available'];
    const waiting = page(both, true, {late: true});
    same('before an answer', cells(waiting, 'bzImage').slice(1), ['Checking\u2026', 'Checking\u2026']);
    same('a file of another name does not wait', cells(waiting, 'bzImage_Custom').slice(1),
        ['Not a FOS release file', 'Not a FOS release file']);
    const said = () => waiting.$('#fog-fos-versions > [aria-live="polite"]').text();
    same('the status before an answer', said(), 'FOS Release: Checking\u2026. Latest: Checking\u2026');
    waiting.table.search('init.xz').draw();
    waiting.answer('release');
    same('the status after one answer', said(), 'FOS Release: 1.8.1. Latest: Checking\u2026');
    waiting.answer('latest');
    same('the status after both', said(), 'FOS Release: 1.8.1. Latest: 20261219-124953');
    same('the search stays', waiting.names(), ['init.xz']);
    waiting.table.search('').draw();
    same('an answer reaches a row that the search hides', cells(waiting, 'bzImage').slice(1), want);
    same('the table is not read out', waiting.$('#fos-files-table').closest('[aria-live]').length, 0);

    const files = JSON.parse(p.$('#fos-files-table').attr('data-rows'));
    const extra = [];
    for (let i = 0; i < 40; i++) {
        extra.push(Object.assign({}, files.find(row => row.name === 'bzImage_Custom'), {name: 'custom' + i}));
    }
    const long = page(both, true, {late: true, pageLength: 2, rows: extra.concat(files)});
    same('a long list shows all its rows, with no pages', [long.$('#fos-files-table tbody tr').length,
        long.$('#fog-fos-versions').find('.dt-paging, .dt-length').length], [40 + files.length, 0]);
    long.answer('release');
    long.answer('latest');
    same('an answer fills a row that is far down the list', cells(long, 'bzImage32.1.8.0').slice(1), want);

    const beforeDraw = page(both, true, {lateLayout: true});
    same('there is no draw before the saved layout', cells(beforeDraw, 'bzImage'), []);
    beforeDraw.layout();
    same('an answer before the first draw', cells(beforeDraw, 'bzImage').slice(1), want);
    same('no error in the page', [p, waiting, long, beforeDraw].map(state => state.errors), [[], [], [], []]);

    // ----------------------------------------- the updates of a remote server
    const html = data.html;
    data.html += '<table id="fog-peer-versions" data-unavailable="None" data-no-update="None newer"><tbody>'
        + data.peers.map((peer, i) => '<tr data-peer-id="' + i + '"><td class="peer-updates"></td></tr>').join('')
        + '</tbody></table>';
    const remote = page({});
    data.html = html;
    data.peers.forEach((peer, i) => same('the updates for a server on ' + peer.versions.version,
        remote.$('[data-peer-id="' + i + '"] .peer-updates').text(), peer.shown));

    // ------------------------------------------------- the storage node table
    const panel = p.$('.kernvers');
    const names = rows => rows.map(function() {
        return p.$(this).children('td').first().text();
    }).get().filter(Boolean).sort();
    const old = panel.find('details');
    check('the storage node backups are in one closed section',
        old.length === 1 && !old[0].open && old.children('summary').text() === 'Backup boot files'
        && JSON.stringify(names(old.find('tr'))) === JSON.stringify(data.backups));
    check('the storage node table has the active files only',
        JSON.stringify(names(panel.find('tr').not(old.find('tr'))))
        === JSON.stringify(data.files.filter(name => !data.backups.includes(name)).sort()));
    data.node.rows.forEach(row => delete row.backup);
    const before = page({});
    check('a node that sends no backup mark keeps one table',
        before.$('.kernvers details').length === 0
        && before.$('.kernvers tbody tr').length === data.files.length);

    process.exit(failed ? 1 : 0);
})();
