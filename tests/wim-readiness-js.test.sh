#!/bin/bash
#
# The box "WIM imaging readiness" and its button in the browser (#3670).
#
# THE RISK. The button writes settings of storage nodes. The dialog must show
# what the post sends, the first click must send nothing, and a refused post
# must not leave an old plan behind the button.
#
# This EXECUTES the real setupWimReadiness(), $.notify and $.notifyFromAPI from
# fog.common.js on a jsdom page with the real jQuery. The requests are recorded
# and answered by the test. Bootstrap's modal and tab are stand-ins that record
# the call.
#
#  - the page asks for the box when its tab is shown, and never before;
#  - a box in no tab (the WinPE Boot Media Overview, #3842) is asked for at
#    once, and its button works as in a tab;
#  - the button shows only with a plan, and it opens the dialog only;
#  - the second click posts the plan of the dialog, once;
#  - after an answer, good or refused, the box loads again;
#  - an old answer that arrives late does not replace a newer one;
#  - a load that fails says "Could not check" and hides the button;
#  - the toast of a new task has the link, as text, and only to a page of FOG.
#
# Needs node and jsdom (tests/lib/find-jsdom.js). With one of them missing the
# test FAILS if CI is set, and prints SKIP otherwise.
#
# Usage: bash tests/wim-readiness-js.test.sh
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

const common = fs.readFileSync(path.join(js, 'fog/fog.common.js'), 'utf8');
const jquery = fs.readFileSync(path.join(js, 'jquery.min.js'), 'utf8');
function cut(start, end) {
    const from = common.indexOf(start);
    const to = common.indexOf(end, from);
    if (from < 0 || to < 0) {
        console.log('FAIL: fog.common.js has no ' + start);
        process.exit(1);
    }
    return common.slice(from, to + end.length);
}
const source = [
    cut('$.escapeHtml = function(', '\n}\n'),
    cut('var TOAST_DELAY = ', ';\n'),
    cut('var TOAST_TYPES = ', '\n};\n'),
    cut('function fogToastContainer(', '\n}\n'),
    cut('$.hideModal = function(', '\n};\n'),
    cut('$.notify = function(', '\n};\n'),
    cut('$.notifyFromAPI = function(', '\n};\n'),
    cut('function setupWimReadiness(', '\n}\n')
].join('\n');

// One page as WimReadinessPage and renderEditTabs() draw it.
function page(active, hash) {
    const dom = new jsdom.JSDOM(
        '<!doctype html><body>'
        + '<a data-bs-toggle="tab" href="#image-general">General</a>'
        + '<a data-bs-toggle="tab" href="#image-wimreadiness">WIM imaging readiness</a>'
        + '<div class="tab-pane ' + (active ? 'active' : '') + '" id="image-wimreadiness">'
        + '<div class="card" id="wim-readiness" data-url="?node=image&amp;id=2&amp;sub=getWimReadiness"'
        + ' data-send="?node=image&amp;id=2&amp;sub=wimturnon" data-error="Could not &lt;b&gt;check">'
        + '<div class="card-body">Loading, please wait...</div>'
        + '<div class="card-footer"><button id="wim-readiness-open" class="btn d-none"></button></div></div></div>'
        + '<div class="modal" id="wim-readiness-modal"><div class="modal-body"></div>'
        + '<button id="wim-readiness-send"></button></div></body>',
        {runScripts: 'outside-only', url: 'https://fog.example/fog/management/index.php?node=image&sub=edit&id=2' + (hash || '')}
    );
    const win = dom.window;
    win.eval(jquery);
    const p = {win: win, $: win.$, gets: [], posts: [], modal: [], tabs: [], toasts: []};
    win.$.ajax = o => { p.gets.push(o); };
    win.$.apiCall = (method, url, data, cb) => { p.posts.push({method, url, data: JSON.parse(JSON.stringify(data)), cb}); };
    win.$.fn.modal = function(what) { p.modal.push(this.attr('id') + ' ' + what); return this; };
    win.$.fn.tab = function(what) { p.tabs.push(this.attr('href') + ' ' + what); return this; };
    win.$.debugLog = () => {};
    win.bootstrap = {Toast: class {
        constructor(el, opts) { this.el = el; p.toasts.push({el: el, opts: opts}); }
        show() {}
        isShown() { return true; }
        dispose() {}
    }};
    win.eval(source + '\nwindow.setupWimReadiness = setupWimReadiness;');
    p.start = () => win.setupWimReadiness();
    p.body = () => win.document.querySelector('#wim-readiness .card-body').innerHTML;
    p.dialog = () => win.document.querySelector('#wim-readiness-modal .modal-body').innerHTML;
    p.hidden = () => win.document.getElementById('wim-readiness-open').classList.contains('d-none');
    p.click = id => win.document.getElementById(id).click();
    return p;
}
const answer = {content: '<ul><li>one</li></ul>', plan: '1:serveHttps', dialog: '<p>node one</p>'};

// ----- when it loads

let p = page(false);
p.start();
check('a hidden tab asks nothing', [p.gets.length, p.tabs], [0, []]);
p.$('a[href="#image-wimreadiness"]').trigger('shown.bs.tab');
check('the tab asks for the box, once, with a GET', p.gets.map(o => [o.url, o.type || o.method || 'GET']),
    [['?node=image&id=2&sub=getWimReadiness', 'GET']]);
p.$('a[href="#image-wimreadiness"]').trigger('shown.bs.tab');
check('a second visit of the tab asks nothing more', p.gets.length, 1);
p = page(false, '#image-wimreadiness');
p.start();
check('the link of a new task opens the tab', p.tabs, ['#image-wimreadiness show']);
p = page(true);
p.start();
check('an open tab asks at once', p.gets.length, 1);
p = page(false);
const boxOfPage = p.win.document.getElementById('wim-readiness');
p.win.document.body.appendChild(boxOfPage);
p.win.document.getElementById('image-wimreadiness').remove();
p.start();
check('a box in no tab asks at once, and shows no tab', [p.gets.length, p.tabs], [1, []]);
p.gets[0].success(answer);
p.click('wim-readiness-open');
p.click('wim-readiness-send');
check('its button opens the dialog and posts the plan', [p.body(), p.modal, p.posts.map(o => o.data)],
    [answer.content, ['wim-readiness-modal show'], [{plan: '1:serveHttps'}]]);
p.posts[0].cb(null, {msg: 'ok'});
check('and then the box loads again', p.gets.length, 2);
p = page(true);
p.start();

// ----- the button and the dialog

check('no answer yet: no button', p.hidden(), true);
p.gets[0].success(answer);
check('the box, the dialog and the button come from one answer', [p.body(), p.dialog(), p.hidden()],
    [answer.content, answer.dialog, false]);
p.click('wim-readiness-open');
check('the first click opens the dialog and sends nothing', [p.modal, p.posts.length], [['wim-readiness-modal show'], 0]);
p.click('wim-readiness-send');
p.click('wim-readiness-send');
check('the second click posts the plan of the dialog, once', p.posts.map(o => [o.method, o.url, o.data]),
    [['post', '?node=image&id=2&sub=wimturnon', {plan: '1:serveHttps'}]]);
p.posts[0].cb({status: 409}, {error: 'changed'});
check('a refused post closes the dialog and loads the box again', [p.modal[1], p.gets.length], ['wim-readiness-modal hide', 2]);
p.gets[1].success({content: 'new', plan: '1:serveHttps,2:serveHttps', dialog: 'both'});
check('the dialog then shows the new plan', [p.body(), p.dialog()], ['new', 'both']);
p.click('wim-readiness-send');
check('and the next post sends the new one', p.posts[1].data, {plan: '1:serveHttps,2:serveHttps'});
p.posts[1].cb(null, {msg: 'ok'});
p.gets[2].success({content: 'done', plan: '', dialog: ''});
check('nothing left: no button', [p.body(), p.dialog(), p.hidden()], ['done', '', true]);
p.click('wim-readiness-send');
check('nothing left: nothing is sent', p.posts.length, 2);

// Bootstrap drops a hide() that lands inside the show fade.
p = page(true);
p.start();
p.gets[0].success(answer);
const fade = {_isShown: true, _isTransitioning: true};
p.win.bootstrap.Modal = {getInstance: () => fade};
p.click('wim-readiness-open');
p.click('wim-readiness-send');
p.posts[0].cb({status: 409}, {error: 'changed'});
check('an answer inside the show fade waits for its end', p.modal, ['wim-readiness-modal show']);
fade._isTransitioning = false;
p.win.document.getElementById('wim-readiness-modal').dispatchEvent(new p.win.Event('shown.bs.modal'));
check('and then closes the dialog', p.modal, ['wim-readiness-modal show', 'wim-readiness-modal hide']);

// ----- two at once, and an error

p = page(true);
p.start();
p.$('#wim-readiness').trigger('fogWimReadinessLoad');
check('the save of the media asks again', p.gets.length, 2);
p.gets[1].success({content: 'second', plan: '', dialog: ''});
p.gets[0].success({content: 'first', plan: '1:serveHttps', dialog: 'old'});
p.gets[0].error();
check('an older answer that arrives late changes nothing', [p.body(), p.dialog(), p.hidden()], ['second', '', true]);
p = page(true);
p.start();
p.gets[0].success(answer);
p.$('#wim-readiness').trigger('fogWimReadinessLoad');
p.gets[1].error();
check('a load that fails says so as text, and hides the button', [p.body(), p.dialog(), p.hidden()],
    ['Could not &lt;b&gt;check', '', true]);
p.click('wim-readiness-send');
check('a load that failed leaves no plan to send', p.posts.length, 0);
p = page(true);
p.win.document.getElementById('wim-readiness').remove();
p.start();
check('a page with no box asks nothing', p.gets.length, 0);

// ----- the toast of a new task

function toast(res) {
    const q = page(false);
    q.$.notifyFromAPI(res);
    const el = q.toasts[0].el;
    return {
        text: el.querySelector('.toast-body').textContent,
        links: [...el.querySelectorAll('a')].map(a => [a.getAttribute('href'), a.innerHTML]),
        stays: false === q.toasts[0].opts.autohide
    };
}
check('the warning, and the link under it', toast({
    title: 't', msg: 'Create tasking succeeded', warning: 'Not ready.', link: {url: '?node=image&sub=edit&id=2#image-wimreadiness', text: 'WIM <b>'}
}), {
    text: 'Create tasking succeeded\nNot ready.WIM <b>',
    links: [['?node=image&sub=edit&id=2#image-wimreadiness', 'WIM &lt;b&gt;']],
    stays: true
});
for (const url of ['javascript:alert(1)', 'https://example.com/?node=image', '//example.com', ' ?node=image']) {
    check('no link to ' + url, toast({title: 't', msg: 'm', link: {url: url, text: 'x'}}).links, []);
}
// The same warning for another image has another link, so it is not a repeat.
function toasts(links) {
    const q = page(false);
    links.forEach(url => q.$.notifyFromAPI({title: 't', msg: 'm', warning: 'w', link: {url: url, text: 'x'}}));
    return q.toasts.map(o => o.el.querySelector('.toast-body a').getAttribute('href'));
}
check('two images, two toasts', toasts(['?node=image&id=1', '?node=image&id=2']), ['?node=image&id=1', '?node=image&id=2']);
check('one image twice, one toast', toasts(['?node=image&id=1', '?node=image&id=1']), ['?node=image&id=1']);
check('a toast with no link is as before', toast({title: 't', msg: 'Saved.'}), {text: 'Saved.', links: [], stays: false});

if (failed) {
    process.exit(1);
}
console.log('ok  ' + passed + ' checks passed');
NODEEOF
