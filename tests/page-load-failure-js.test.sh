#!/bin/sh
# A page load that fails in the browser gives the page back and says why. The
# page stayed gray behind a spinner, because doPageLoad() had no fail handler.
#
# The whole page loader of fog.common.js runs here in node, on a stand-in for
# jQuery whose requests the test answers.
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
const from = text.indexOf('  var ajaxPageLoading = false;');
const end = text.indexOf('  function renderPage(req){', from);
if (from < 0 || end < 0) {
    console.error('FAIL: the page loader is not found');
    process.exit(1);
}
const fails = [];
const same = (what, want, got) => {
    if (JSON.stringify(want) !== JSON.stringify(got)) {
        fails.push(what + ': want ' + JSON.stringify(want) + ', got ' + JSON.stringify(got));
    }
};
const base = '/fog/management/index.php';

// One browser tab on the host list.
const open = () => {
    const tab = { overlays: 0, locked: false, content: 'old', toasts: [], requests: [], pushed: [] };
    const location = new URL('https://fog.example' + base + '?node=host');
    const go = url => { location.href = new URL(url, location.href).href; };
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
    const $ = what => ({ '#ajaxPageWrapper': wrapper, body: body }[what] || other);
    $.notify = (title, message, type) => tab.toasts.push([title, message, type]);
    $.xhrPool = { abortAll: () => tab.requests.filter(r => !r.over).forEach(r => r.fail({}, 'abort')) };
    $.ajax = () => {
        const request = { over: false };
        const promise = {};
        ['done', 'fail'].forEach(way => {
            let handler = () => {};
            promise[way] = fn => { handler = fn; return promise; };
            request[way] = (...args) => { request.over = true; handler(...args); };
        });
        tab.requests.push(request);
        return promise;
    };
    const window = { location };
    const history = { pushState: (state, title, url) => { tab.pushed.push([state.target, url]); go(url); } };
    const loader = new Function(
        '$', 'window', 'history', 'document', 'reinitialize', 'clearAllIntervals', 'renderPage',
        text.slice(from, end) + 'return { load: doPageLoad, busy: () => ajaxPageLoading };'
    )($, window, history, { title: '' }, () => {}, () => {}, () => {});
    return Object.assign(tab, {
        load: url => loader.load(url, other),
        back: url => { go(url); window.onpopstate({ state: { target: url } }); },
        last: () => tab.requests[tab.requests.length - 1],
        state: () => ({
            overlays: tab.overlays, locked: tab.locked, busy: loader.busy(),
            content: tab.content, address: location.pathname + location.search,
        }),
    });
};
const page = (address, content) => ({ overlays: 0, locked: false, busy: false, content, address });
const generic = 'The page could not be loaded. Try again.';

const answers = [
    ['JSON with an error', { responseJSON: { title: 'Service unavailable', error: 'No list.' } }, ['Service unavailable', 'No list.', 'error']],
    ['JSON without one', { responseJSON: {} }, ['Error', generic, 'error']],
    ['HTML', { status: 503, responseText: '<h1>no</h1>' }, ['Error', generic, 'error']],
    ['no answer', { status: 0 }, ['Error', generic, 'error']],
];
for (const [what, answer, toast] of answers) {
    const tab = open();
    tab.load(base + '?node=image');
    same(what + ': loading', { overlays: 1, locked: true, busy: true }, (({ overlays, locked, busy }) => ({ overlays, locked, busy }))(tab.state()));
    tab.last().fail(answer, 'error', '');
    same(what + ': the old page is back', page(base + '?node=host', 'old'), tab.state());
    same(what + ': one toast', [toast], tab.toasts);
    same(what + ': no history entry', [], tab.pushed);
}

// The second click aborts the first load, whose handler runs inside the second.
const twice = open();
twice.load(base + '?node=image');
twice.load(base + '?node=snapin');
same('an aborted load shows nothing', [], twice.toasts);
same('and leaves the loading state to the next one', [true, true, true],
    [twice.state().overlays > 0, twice.state().locked, twice.state().busy]);
twice.last().done('new', 'success', { getResponseHeader: () => '[]' });
same('which then loads', page(base + '?node=snapin', 'new'), twice.state());

// Back changes the address before the load, so a failure changes it back.
twice.back(base + '?node=host');
twice.last().fail({ status: 0 }, 'error', '');
same('a failed Back keeps the page and its address', page(base + '?node=snapin', 'new'), twice.state());

if (fails.length) {
    console.error('FAIL\n  - ' + fails.join('\n  - '));
    process.exit(1);
}
console.log('ok  a failed page load gives the page back');
JS
