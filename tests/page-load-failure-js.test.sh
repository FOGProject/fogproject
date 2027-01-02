#!/bin/sh
# A page load that fails in the browser leaves the old page alive and says
# why. The page stayed gray behind a spinner, because doPageLoad() had no fail
# handler, and its timers were stopped before the new page was there.
#
# The request list, the timer list and the whole page loader of fog.common.js
# run here in node, on a stand-in for jQuery whose requests the test answers.
#
# Usage: sh tests/page-load-failure-js.test.sh
# Exit status 0 = pass or skip, 1 = fail.
if ! command -v node >/dev/null 2>&1; then
    echo "SKIP page load failure: node is not installed"
    exit 0
fi
cd "$(dirname "$0")/.." || exit 1
node - <<'JS'
const text = require('fs').readFileSync('packages/web/management/js/fog/fog.common.js', 'utf8');
const cut = (start, end) => {
    const from = text.indexOf(start);
    const to = text.indexOf(end, from);
    if (from < 0 || to < 0) {
        console.error('FAIL: fog.common.js has no "' + start + '"');
        process.exit(1);
    }
    return text.slice(from, to);
};
const source = cut('$.xhrPool = {', '/**\n * Resolvable edit conflicts.')
    + cut('$.apiErrorText = ', '$.notifyFromAPI = ')
    + cut('var intervals = [];', '/**\n *  Handle \'ajax-ified\' links.')
    + cut('  var ajaxPageLoading = false;', '  function renderPage(req){');
const fails = [];
const same = (what, want, got) => {
    if (JSON.stringify(want) !== JSON.stringify(got)) {
        fails.push(what + ': want ' + JSON.stringify(want) + ', got ' + JSON.stringify(got));
    }
};
const base = '/fog/management/index.php';

// One browser tab on the host list, with one open menu branch. renderPage
// stands for the scripts of a new page.
const open = (renderPage = () => {}) => {
    const tab = { overlays: 0, locked: false, content: 'old', menuOpen: true, toasts: [], requests: [], reloads: 0, left: [] };
    const location = new URL('https://fog.example' + base + '?node=host');
    const go = url => { location.href = new URL(url, location.href).href; };
    location.reload = () => { tab.reloads++; };
    location.assign = url => { tab.left.push(url); };
    const timers = new Map();
    let settings = {};
    const wrapper = {
        setLoading: on => { tab.overlays = on ? tab.overlays + 1 : 0; },
        empty: () => wrapper,
        html: data => { tab.content = data; },
    };
    const body = {
        addClass: () => { tab.locked = true; },
        removeClass: () => { tab.locked = false; },
    };
    // Any other element answers itself to every call.
    const other = new Proxy(function() {}, { get: () => other, apply: () => other });
    // Holds no link, so a page load collapses it.
    const branch = {
        find: () => [],
        removeClass: () => { tab.menuOpen = false; return branch; },
        children: () => other,
    };
    const each = items => ({ each: fn => items.slice().forEach((item, i) => fn.call(item, i, item)) });
    const $ = what => {
        if (Array.isArray(what)) {
            return each(what);
        }
        return { '#ajaxPageWrapper': wrapper, body: body, '.sidebar-menu .nav-item.menu-open': each([branch]) }[what]
            || (what === branch ? branch : other);
    };
    $.notify = (title, message, type) => tab.toasts.push([title, message, type]);
    $.ajaxSettings = { xhr: () => ({}) };
    $.ajaxSetup = options => { settings = options; };
    $.ajax = (url, options = {}) => {
        const handlers = { done: [], fail: [], always: [] };
        const request = { url, over: false };
        const native = options.xhr && options.xhr();
        const end = (way, args) => {
            if (request.over) {
                return;
            }
            request.over = true;
            handlers[way].concat(handlers.always).forEach(fn => fn(...args));
            settings.complete(request);
        };
        ['done', 'fail', 'always'].forEach(way => {
            request[way] = fn => { handlers[way].push(fn); return request; };
        });
        // `landed` is the address that answered, after a redirect.
        request.answer = (data, headers = { 'X-FOG-Stylesheets': '[]' }, landed) => {
            if (landed) {
                native.responseURL = new URL(landed, location.href).href;
            }
            end('done', [data, 'success', { getResponseHeader: name => headers[name] || null }]);
        };
        request.breaks = (answer = { status: 0 }) => end('fail', [answer, 'error', '']);
        request.abort = () => end('fail', [{ status: 0 }, 'abort', 'abort']);
        // jQuery upper-cases the method and gives it as `type`.
        settings.beforeSend(request, { type: (options.type || options.method || 'GET').toUpperCase() });
        tab.requests.push(request);
        return request;
    };
    const window = { location, setInterval: fn => { timers.set(timers.size + 1, fn); return timers.size; } };
    const history = {
        pushState: (state, title, url) => go(url),
        replaceState: (state, title, url) => go(url),
    };
    const loader = new Function(
        '$', 'window', 'history', 'document', 'clearInterval', 'reinitialize', 'renderPage',
        source + 'return { load: doPageLoad, busy: () => ajaxPageLoading };'
    )($, window, history, { title: '' }, id => timers.set(id, null), () => {}, () => renderPage(tab));
    return Object.assign(tab, {
        $,
        history,
        every: window.setInterval,
        every5s: fn => window.setInterval(fn),
        tick: () => [...timers.values()].forEach(fn => fn && fn()),
        click: query => { loader.load(base + query, other); return tab.requests[tab.requests.length - 1]; },
        back: query => {
            go(base + query);
            window.onpopstate({ state: { target: base + query } });
            return tab.requests[tab.requests.length - 1];
        },
        state: () => ({
            overlays: tab.overlays, locked: tab.locked, busy: loader.busy(), content: tab.content,
            address: location.search, menuOpen: tab.menuOpen, reloads: tab.reloads,
        }),
    });
};
const page = (address, content, more = {}) => Object.assign(
    { overlays: 0, locked: false, busy: false, content, address, menuOpen: true, reloads: 0 },
    more
);
const generic = 'The page could not be loaded. Try again.';

const answers = [
    ['JSON with an error', { responseJSON: { title: 'Service unavailable', error: 'No list.' } }, ['Service unavailable', 'No list.', 'error']],
    [
        'an internal error',
        { responseJSON: { title: 'Internal error', error: 'Failed.', code: 'server.internal', instance: 'urn:fog:request:0a1b0a1b0a1b0a1b0a1b0a1b0a1b0a1b' } },
        ['Internal error', 'Failed.\nReference: 0a1b0a1b0a1b0a1b0a1b0a1b0a1b0a1b', 'error'],
    ],
    ['JSON without one', { responseJSON: {} }, ['Error', generic, 'error']],
    ['HTML', { status: 503, responseText: '<h1>no</h1>' }, ['Error', generic, 'error']],
    ['no answer', { status: 0 }, ['Error', generic, 'error']],
];
for (const [what, answer, toast] of answers) {
    const tab = open();
    const load = tab.click('?node=image');
    same(what + ': loading', page('?node=host', 'old', { overlays: 1, locked: true, busy: true }), tab.state());
    load.breaks(answer);
    same(what + ': the old page is back', page('?node=host', 'old'), tab.state());
    same(what + ': one toast', [toast], tab.toasts);
}

// The second click aborts the first load, whose handler runs inside the second.
{
    const tab = open();
    tab.click('?node=image');
    const load = tab.click('?node=snapin');
    same('an aborted load shows nothing', [], tab.toasts);
    same('and leaves the loading state to the next one', [true, true, true],
        [tab.state().overlays > 0, tab.state().locked, tab.state().busy]);
    load.answer('new');
    same('which then loads', page('?node=snapin', 'new', { menuOpen: false }), tab.state());
}

// The timers of the old page: they run until the new page is here, not longer.
{
    const seen = [];
    const tab = open(t => t.every5s(() => seen.push('new page')));
    tab.every5s(() => { seen.push('poll on ' + tab.content); tab.$.ajax('poll').fail(() => seen.push('poll ended on ' + tab.content)); });
    tab.click('?node=image').breaks();
    tab.tick();
    same('the old page polls after a failed load', ['poll on old'], seen);
    tab.requests[tab.requests.length - 1].answer('');
    seen.length = 0;
    const load = tab.click('?node=image');
    tab.tick();
    load.answer('new');
    same('a poll that started during the load ends before the new content', ['poll on old', 'poll ended on old'], seen);
    seen.length = 0;
    tab.tick();
    same('then only the timer of the new page runs', ['new page'], seen);
}

// A save that starts while the next page loads is not cut off.
{
    const tab = open();
    const load = tab.click('?node=image');
    const save = tab.$.ajax('save', { type: 'post' });
    const read = tab.$.ajax('read');
    load.answer('new');
    same('a new page ends the reads of the old one, not its saves', [false, true], [save.over, read.over]);
    tab.click('?node=host');
    same('the save is still in the list for the next page load', true, save.over);
}

// A signed-out answer: a full navigation, and the old page is not touched.
{
    const tab = open();
    tab.click('?node=image').answer('form', {});
    same('a signed-out answer opens the page in full', [base + '?node=image'], tab.left);
    same('and leaves the content', 'old', tab.state().content);
}

// Back changes the address before the load.
{
    const tab = open();
    tab.click('?node=image').answer('new');
    tab.back('?node=host').breaks();
    same('a failed Back reloads the page of the address', page('?node=host', 'new', { menuOpen: false, reloads: 1 }), tab.state());
    same('without a toast', [], tab.toasts);
}
{
    const tab = open();
    tab.back('?node=user');
    tab.click('?node=image').breaks();
    same('Back that did not load, then a failed click: reload', page('?node=user', 'old', { reloads: 1 }), tab.state());
    same('and no toast', [], tab.toasts);
}
{
    const tab = open();
    tab.back('?node=user').answer('user');
    tab.click('?node=image').breaks();
    same('Back that loaded, then a failed click: no reload', page('?node=user', 'user', { menuOpen: false }), tab.state());
    same('but a toast', 1, tab.toasts.length);
}
// A redirect: the address is the page that answered, and the two agree again.
{
    const tab = open();
    tab.back('?node=user').answer('home', undefined, base + '?node=home&contentOnly=true');
    same('Back to a page that redirects', page('?node=home', 'home', { menuOpen: false }), tab.state());
    tab.click('?node=image').breaks();
    same('then a failed click: no reload', page('?node=home', 'home', { menuOpen: false }), tab.state());
    tab.click('?node=image').answer('list', undefined, base + '?node=host&contentOnly=true');
    same('a click that redirects', page('?node=host', 'list', { menuOpen: false }), tab.state());
}
// A timer of the old page can ask if the next page is on its way.
{
    const tab = open();
    const load = tab.click('?node=image');
    same('a page is loading', true, tab.$.pageLoading());
    load.answer('new');
    same('and is here', false, tab.$.pageLoading());
    tab.click('?node=host').breaks();
    same('or did not come', false, tab.$.pageLoading());
}
// An overview page puts the selected item in the address by itself.
{
    const tab = open();
    tab.history.replaceState(null, '', base + '?node=image&sub=overview&id=5');
    tab.click('?node=host').breaks();
    same('a failed click keeps the address that an overview page set', page('?node=image&sub=overview&id=5', 'old'), tab.state());
}

// The list of requests: an abort can start a new request, which stays in it.
{
    const tab = open();
    ['one', 'two', 'three'].forEach(url => tab.$.ajax(url));
    tab.$.xhrPool.abortAll();
    same('every request of the list is aborted', [true, true, true], tab.requests.map(r => r.over));
    let again = null;
    tab.$.ajax('poll').always(() => { again = tab.$.ajax('again'); });
    tab.$.xhrPool.abortAll();
    same('one that an abort started goes on', false, again.over);
    tab.$.xhrPool.abortAll();
    same('and stays in the list for the next time', true, again.over);
}

if (fails.length) {
    console.error('FAIL\n  - ' + fails.join('\n  - '));
    process.exit(1);
}
console.log('ok  a failed page load leaves the old page alive');
JS
