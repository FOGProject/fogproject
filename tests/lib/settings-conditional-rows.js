'use strict';
// The page half of tests/settings-conditional-rows.test.php: the FOG Settings
// body the real page rendered, in jsdom, with jQuery, fog.common.js,
// fog.conditional.fields.js and fog.about.settings.js.
//
//   node settings-conditional-rows.js data.json repo-root
const fs = require('fs');
const [file, repo] = process.argv.slice(2);
const jsdom = require('./find-jsdom.js')(repo);
if (!jsdom) {
    console.log((process.env.CI ? 'FAIL' : 'SKIP') + ': jsdom is not installed');
    process.exit(process.env.CI ? 1 : 0);
}
const {when, fragments} = JSON.parse(fs.readFileSync(file, 'utf8'));
const js = repo + '/packages/web/management/js/';
const read = name => fs.readFileSync(js + name, 'utf8');

let failed = 0;
function check(name, ok) {
    console.log((ok ? 'PASS: ' : 'FAIL: ') + name);
    failed += ok ? 0 : 1;
}

// The page as settings() draws it, with the body fragment in it. A save
// answers only when `reload` names the body to come back.
function page(body) {
    const errors = [];
    const virtual = new jsdom.VirtualConsole();
    virtual.on('jsdomError', e => errors.push(e.message));
    virtual.on('error', e => errors.push(String(e)));
    const w = new jsdom.JSDOM('<!doctype html><body></body>', {
        runScripts: 'outside-only',
        pretendToBeVisual: true,
        virtualConsole: virtual,
        url: 'http://localhost/fog/management/index.php'
    }).window;
    w.eval(read('jquery.min.js'));
    w.Pace = {track: fn => fn(), ignore: fn => fn()};
    w.eval(read('fog/fog.common.js'));
    w.eval(read('fog/fog.conditional.fields.js'));
    w.document.body.innerHTML = '<input id="settings-search">'
        + '<div id="settings-content">' + body + '</div>';
    const $ = w.jQuery;
    const state = {reload: null};
    w.Common = Object.assign(w.Common || {}, {
        node: 'about', sub: 'settings', search: '', iCheck: () => {}
    });
    w.$_GET = {};
    w.jscolor = function () {};
    $.fn.slider = $.fn.tooltip = function () {
        return this;
    };
    $.notify = () => {};
    // fog.notices.js of the page shell. notices-bar.test.sh tests the call.
    $.fogLoadNotices = () => {};
    $.apiCall = (method, url, data, done) => {
        if (state.reload !== null && done) {
            done();
        }
    };
    $.get = (url, done) => done(state.reload);
    w.eval(read('fog/about/fog.about.settings.js'));

    const el = id => w.document.getElementById(id);
    const fire = (node, type) => node.dispatchEvent(new w.Event(type, {bubbles: true}));
    const wrapper = key => {
        const label = w.document.querySelector('label[for="' + key + '"]');
        return label && label.closest('.settings-when');
    };
    return {
        w: w,
        el: el,
        state: state,
        errors: errors,
        wrapper: wrapper,
        shown: key => !wrapper(key).classList.contains('d-none'),
        // Turns one controller on or off the way a person does.
        turn: (id, on) => {
            const condition = controllers[id];
            if (condition.not) {
                el(id).value = on ? 'x' : '';
            } else if (condition.min !== undefined) {
                el(id).value = on ? String(condition.min) : '0';
            } else {
                el(id).checked = on;
            }
            fire(el(id), 'change');
        },
        search: term => {
            el('settings-search').value = term;
            fire(el('settings-search'), 'input');
        },
        badges: () => Array.from(w.document.querySelectorAll('#settings-nav a'))
            .map(a => [a.getAttribute('data-cat'), Number(a.querySelector('.badge').textContent)]),
        // The settings of each category that are on the screen.
        counted: () => Array.from(w.document.querySelectorAll('.settings-panel'))
            .map(panel => [
                panel.getAttribute('data-cat'),
                Array.from(panel.querySelectorAll('fieldset .settings-row'))
                    .filter(row => !row.closest('.settings-when.d-none')).length
            ]),
        settle: () => new Promise(done => w.setTimeout(done, 80))
    };
}

const controllers = {};
Object.values(when).forEach(rule => Object.assign(controllers, rule));
const keys = Object.keys(when);
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);

(async function () {
    let p = page(fragments.off);
    await p.settle();
    check('the scripts run with no error: ' + p.errors.join('; '), !p.errors.length);
    check('each ruled setting sits in a wrapper of its own',
        keys.every(key => p.wrapper(key)
            && p.wrapper(key).querySelectorAll('.settings-row').length === 1));
    check('with each controller off, each ruled setting is off the screen: '
        + keys.filter(key => p.shown(key)).join(', '),
    keys.every(key => !p.shown(key)));
    check('a setting with no rule has no wrapper',
        !p.wrapper('FOG_PROXY_IP') && !p.wrapper('FOG_API_TOKEN'));
    check('no rule hides the page', !p.el('FOG_PROXY_IP').closest('.d-none'));

    // Badges: the settings that apply, in each category.
    check('the badges count the settings that apply: ' + JSON.stringify(p.badges()),
        same(p.badges(), p.counted()));
    const total = list => list.reduce((sum, one) => sum + one[1], 0);
    check('and leave the hidden ones out',
        total(p.badges()) === p.w.document.querySelectorAll('fieldset .settings-row').length - keys.length);
    check('the email test rows are not counted',
        p.w.document.querySelectorAll('.settings-panel[data-cat="FOG Email Settings"] .settings-row').length === 4
        && p.badges().filter(one => one[0] === 'FOG Email Settings')[0][1] === 2);

    // Each rule: all its controllers on shows it; any one off hides it.
    for (const key of keys) {
        const names = Object.keys(when[key]);
        names.forEach(id => p.turn(id, true));
        const on = p.shown(key);
        const offAlone = names.every(id => {
            p.turn(id, false);
            const hidden = !p.shown(key);
            p.turn(id, true);
            return hidden;
        });
        names.forEach(id => p.turn(id, false));
        check(key + ' shows with ' + names.join(' and ') + ', and needs each one', on && offAlone);
    }

    // A masked value, as a viewer gets for a sensitive setting, is not empty.
    p.el('FOG_PROXY_IP').value = '********************************';
    p.el('FOG_PROXY_IP').dispatchEvent(new p.w.Event('change', {bubbles: true}));
    check('a masked controller value counts as not empty', p.shown('FOG_PROXY_PORT'));
    p.turn('FOG_PROXY_IP', false);

    // Search.
    p.search('FOG_PROXY_PORT');
    const row = p.wrapper('FOG_PROXY_PORT').querySelector('.settings-row');
    const layout = p.w.document.querySelector('.settings-layout');
    check('a search marks the layout and leaves the found row in',
        layout.classList.contains('searching') && !row.classList.contains('d-none'));
    check('the found row carries the note that names its controller',
        /no effect now\. It depends on FOG_PROXY_IP\./.test(
            (row.querySelector('.settings-when-note') || {}).textContent || ''));
    check('the note names every controller of a chain',
        /It depends on FOG_PROXY_IP, FOG_PROXY_USERNAME\./.test(
            p.wrapper('FOG_PROXY_PASSWORD').textContent));
    check('a row the search does not match is hidden inside its wrapper',
        p.wrapper('PINGHOSTPORT').querySelector('.settings-row').classList.contains('d-none'));
    p.search('');
    check('clearing the search takes the mark off, and the row stays hidden',
        !layout.classList.contains('searching') && !p.shown('FOG_PROXY_PORT'));

    // A save of a controller reloads the body, and the badges follow.
    p.state.reload = fragments.on;
    p.turn('FOG_REGISTRATION_ENABLED', true);
    await p.settle();
    check('after the reload each ruled setting is on the screen: '
        + keys.filter(key => !p.shown(key)).join(', '),
    keys.every(key => p.shown(key)));
    check('and the badges count them all',
        same(p.badges(), p.counted())
        && total(p.badges()) === p.w.document.querySelectorAll('fieldset .settings-row').length);

    // A category whose rows are all hidden says so, and names what they
    // depend on. One with a row on the screen does not.
    p = page(fragments.off);
    await p.settle();
    const line = category => p.w.document.querySelector(
        '.settings-panel[data-cat="' + category + '"] .settings-empty-note');
    const ping = 'Ping Host Settings';
    check('an empty category shows one line that names its controllers',
        !!line(ping) && !line(ping).classList.contains('d-none')
        && /no effect now\. They depend on PINGHOSTGLOBALENABLED\./.test(line(ping).textContent));
    check('a category with a row that has no rule has no such line',
        !line('First') && !line('FOG Email Settings'));
    p.turn('PINGHOSTGLOBALENABLED', true);
    check('the line goes when the rows come back', !!line(ping) && line(ping).classList.contains('d-none'));
    p.turn('PINGHOSTGLOBALENABLED', false);
    check('and returns when they leave', !!line(ping) && !line(ping).classList.contains('d-none'));

    // A save that is refused (the apiCall stub never answers success) does not
    // reload the body. The badge still agrees with the rows.
    const badge = category => p.badges().filter(one => one[0] === category)[0][1];
    p.turn('PINGHOSTGLOBALENABLED', true);
    check('after a refused save the badge counts the rows on the screen: ' + JSON.stringify(p.badges()),
        badge(ping) === 3 && same(p.badges(), p.counted()));
    p.turn('PINGHOSTGLOBALENABLED', false);
    check('and again when the control goes back', badge(ping) === 0 && same(p.badges(), p.counted()));
    // An AJAX page change runs the script again: the handler does not stack.
    p.w.eval(read('fog/about/fog.about.settings.js'));
    const bound = (p.w.jQuery._data(p.el('settings-content'), 'events').change || [])
        .filter(one => one.namespace === 'fogcount');
    check('the body has one count handler after the script runs twice', bound.length === 1);

    // A search, then a click on a category the search did not match.
    p = page(fragments.on);
    await p.settle();
    const $ = p.w.jQuery;
    const pingPanel = p.w.document.querySelector('.settings-panel[data-cat="' + ping + '"]');
    p.search('FOG_PROXY_PORT');
    check('the search hides a category with no match', pingPanel.classList.contains('d-none'));
    $('#settings-nav a[data-cat="' + ping + '"]').trigger('click');
    check('a click on that category shows its panel',
        pingPanel.classList.contains('active') && !pingPanel.classList.contains('d-none'));

    // A viewer without settings.edit.
    p = page(fragments.viewer);
    await p.settle();
    check('viewer: the fieldsets are disabled',
        Array.from(p.w.document.querySelectorAll('fieldset')).every(set => set.disabled));
    check('viewer: the same settings are off the screen',
        keys.every(key => !p.shown(key)));
    check('viewer: the badges count the same way', same(p.badges(), p.counted()));

    // Without audit.manage the retention rows are not there at all.
    p = page(fragments.noaudit);
    await p.settle();
    check('no audit.manage: no error, and the other rules still apply',
        !p.errors.length && !p.wrapper('FOG_AUDIT_RETENTION_DAYS') && !p.shown('PINGHOSTPORT'));

    // A controller that is not on the page shows the setting.
    p = page(fragments.nocontroller);
    await p.settle();
    check('a rule whose controller is not on the page shows the row',
        !p.el('FOG_PROXY_IP') && p.shown('FOG_PROXY_PORT') && p.shown('FOG_PROXY_PASSWORD'));

    process.exit(failed ? 1 : 0);
}());
