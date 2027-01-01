'use strict';
// A page for a test in jsdom, with the real jQuery and the whole real
// fog.common.js, and the counter of its checks. Without jsdom the test FAILS
// if CI is set, and skips otherwise.
const fs = require('fs');
const path = require('path');
const js = path.join(__dirname, '../../packages/web/management/js');
const jsdom = require('./find-jsdom.js')(path.join(__dirname, '../..'));
const base = 'https://fog.example/fog/management/index.php';
let failures = 0;

if (!jsdom) {
    console.log((process.env.CI ? 'FAIL' : 'SKIP') + ': jsdom was not found (set FOG_JSDOM_PATH)');
    process.exit(process.env.CI ? 1 : 0);
}
// Until finish(): a test that waits for something that never comes just ends.
process.exitCode = 1;

const wait = ms => new Promise(done => setTimeout(done, ms));
// Waits until a state is there, and gives up after about 5 seconds. The check
// that follows then fails, with what the page shows.
const until = async isDone => {
    for (let i = 0; i < 500 && !isDone(); i++) {
        await wait(10);
    }
};

module.exports = {
    base,
    until,
    // options.address: what follows index.php. options.tables: load DataTables
    // and its style sheet.
    open: (body, options = {}) => {
        const css = options.tables
            ? fs.readFileSync(path.join(js, '../css/datatables.min.css'), 'utf8') : '';
        const win = new jsdom.JSDOM('<!doctype html><head><style>' + css + '</style></head><body>' + body + '</body>', {
            url: base + (options.address || ''),
            runScripts: 'outside-only',
            pretendToBeVisual: true,
        }).window;
        const run = file => win.eval(fs.readFileSync(path.join(js, file), 'utf8'));
        run('jquery.min.js');
        if (options.tables) {
            run('datatables.min.js');
        }
        win.Pace = {};
        run('fog/fog.common.js');
        return win;
    },
    // Waits a moment, and then until no dialog of the page opens or closes:
    // Bootstrap drops a hide() before that.
    settle: async win => {
        await wait(30);
        await until(() => !win.$('.modal').toArray().some(el => {
            const modal = win.bootstrap.Modal.getInstance(el);
            return modal && modal._isTransitioning;
        }));
    },
    // settle(), and then until each table has its saved layout. Before that, a
    // table has no rows, and a click on one selects nothing.
    ready: async win => {
        await module.exports.settle(win);
        await until(() => win.$.fn.dataTable.tables().every(table => win.$(table).DataTable().ready()));
        // The page can fill a table one step later.
        await wait(10);
    },
    check: (name, want, got) => {
        const ok = JSON.stringify(want) === JSON.stringify(got);
        failures += ok ? 0 : 1;
        console.log((ok ? 'ok: ' : 'FAIL: ') + name
            + (ok ? '' : ': want ' + JSON.stringify(want) + ', got ' + JSON.stringify(got)));
    },
    finish: () => process.exit(failures ? 1 : 0),
};
