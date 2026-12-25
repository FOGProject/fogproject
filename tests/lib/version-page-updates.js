'use strict';
// The page half of tests/version-page-updates.test.php: the version page
// markup in jsdom, with jQuery and the real fog.about.home.js.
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
function page(catalogs, copyWorks, latestFirst) {
    const w = new jsdom.JSDOM('<!doctype html><body>' + data.html + '</body>', {
        runScripts: 'outside-only',
        url: 'http://fog.example/fog/management/index.php?node=about&sub=home'
    }).window;
    w.eval(read('jquery.min.js'));
    const $ = w.jQuery;
    const state = {w: w, $: $, copied: []}, late = [];
    w.document.execCommand = command => {
        const field = w.document.activeElement;
        state.copied.push([command, field.value.substring(field.selectionStart, field.selectionEnd)]);
        return copyWorks !== false;
    };
    $.ajax = options => {
        const request = $.Deferred();
        const catalog = options.data && options.data.fosChannel;
        if (catalog) {
            if (latestFirst && catalog === 'release') {
                late.push(() => request.resolve(catalogs.release));
            } else if (options.data.sub === 'getKernels' && catalogs[catalog]) {
                request.resolve(catalogs[catalog]);
            } else {
                request.reject({});
            }
        } else if (/updateinfo\.php$/.test(options.url)) {
            request.resolve(data.updates);
        } else if (/kernelvers\.php$/.test(options.url)) {
            options.success.call(options.context, JSON.stringify(data.node));
        }
        return request.promise();
    };
    $.getJSON = url => $.ajax({url: url});
    w.eval(read('fog/about/fog.about.home.js'));
    late.forEach(answer => answer());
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
        === JSON.stringify([['Channel', 'Available FOG version', 'Update command'], [3, 3, 3]]));
    const answered = data.updates;
    data.updates = {rows: answered.rows.map((row, i) => Object.assign({}, row, {status: i === 1 ? 'No answer' : ''}))};
    const silent = page({});
    check('one status text shows the Status column for each row', JSON.stringify(table(silent))
        === JSON.stringify([['Channel', 'Available FOG version', 'Status', 'Update command'], [4, 4, 4]])
        && silent.$('#fog-update-information tbody tr').eq(1).children().eq(2).text() === 'No answer');
    data.updates = answered;

    // --------------------------------------------------------- the FOS columns
    const cells = (state, name) => state.$('#fog-fos-versions tbody tr').filter(function() {
        return state.$(this).children('th').text() === name;
    }).children('td').slice(1).map(function() {
        return state.$(this).text();
    }).get();
    const is = (label, state, name, want) => {
        const got = cells(state, name);
        check(label + ': ' + JSON.stringify(got), JSON.stringify(got) === JSON.stringify(want));
    };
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
    [p, page({release: data.release, latest: data.latest}, true, true)].forEach((state, i) => {
        is('a release init with the same Buildroot is older than a later Latest build, answer order ' + i, state,
            'init_32.xz', [init + '1.8.1', init + '1.8.1', init + '20261219-124953Update available']);
    });
    is('a release before the published one is older than both', p, 'init_32.xz.1.8.0',
        [init + '1.8.0', init + '1.8.1Update available', init + '20261219-124953Update available']);
    const same = JSON.parse(JSON.stringify(data.latest));
    same.companions.forEach(row => { row.created = 1; });
    is('a release init is not older than an earlier Latest build', page({release: data.release, latest: same}),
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
        && before.$('.kernvers tr').length === data.files.length + 1);

    process.exit(failed ? 1 : 0);
})();
