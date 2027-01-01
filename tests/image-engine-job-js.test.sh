#!/bin/sh
# The change of an imaging engine that deletes the files of the image first
# (#3643), run in node with the shipped script. The dialog for an image with
# no data is in tests/image-engine-change-js.test.sh.
#  - the dialog names each folder, each generation and what else to know, and
#    offers only the delete button;
#  - that button is off until the typed name is the name of the image, and it
#    posts once;
#  - an image, node, folder or user name comes out as text, never as markup;
#  - the card asks enginestatus each 10 seconds, one request at a time, and
#    draws the answer;
#  - a failed poll changes nothing, and shows no toast;
#  - an answer with no job loads the page again, once;
#  - no request without the card, or with the card of another page;
#  - no request while the next page loads: its answer can reload the window;
#  - a late answer does not draw over a new one;
#  - Retry and Cancel ask first, and Cancel says if files can be gone.
#
# Usage: sh tests/image-engine-job-js.test.sh
# Exit status 0 = pass or skip, 1 = fail.
if ! command -v node >/dev/null 2>&1; then
    echo "SKIP the engine change with a delete: node is not installed"
    exit 0
fi
cd "$(dirname "$0")/.." || exit 1
node - <<'JS'
const fs = require('fs');
const js = fs.readFileSync('packages/web/management/js/fog/image/fog.image.edit.js', 'utf8');
const fails = [];
const same = (what, want, got) => {
    if (JSON.stringify(want) !== JSON.stringify(got)) {
        fails.push(what + ': want ' + JSON.stringify(want) + ', got ' + JSON.stringify(got));
    }
};
// The dialog and the card are two sections of the script.
const section = (from, to) => {
    const start = js.indexOf(from), end = js.indexOf(to, start);
    if (start < 0 || end < 0) {
        console.error('FAIL: the engine change with a delete is not in fog.image.edit.js: ' + from);
        process.exit(1);
    }
    return js.slice(start, end);
};
const code = section('var engineModal = ', '// ------') + '\n' + section('var engineJobCard = ', 'if (Common.search');
same('no timer that doPageLoad() cannot clear', false, /setTimeout\(/.test(code));

// The texts that PHP puts in data-i18n.
const dialogI18n = {
    toWim: 'No data: {name} from {from} to {to}?', toPartclone: 'No data, back: {name} from {from} to {to}?',
    loading: 'Checking...',
    'delete': 'Change {name} from {from} to {to}? FOG first deletes the files.',
    folders: 'FOG deletes these folders:', folder: '{folder} on {node}',
    folderOutside: '{folder} on {node} (this storage node is not in a storage group of the image)',
    generations: 'FOG deletes these archived generations: {numbers}',
    deleteNotes: ['PINs are revoked.', 'Older paths stay.', 'Do not copy files.'],
    reset: 'FOG resets.', unsaved: 'Unsaved changes are lost.', schedules: 'These schedules cannot run:',
    notChecked: 'Not checked: %s.', refused: 'FOG cannot change it now:', failed: 'No answer.'
};
const cardI18n = {
    title: 'Imaging engine change: {from} to {to}', by: 'Started by {user}, {time}', updated: 'Last change: {time}',
    steps: { queued: 'Waiting to start', files: 'Deleting files', archives: 'Deleting archived generations', settling: 'Last check', failed: 'Stopped' },
    cancel: 'Cancel? No file is deleted yet.', cancelStarted: 'Cancel? Files are deleted already.', retry: 'Retry?'
};

// The page as PHP renders it, one object for each selector.
let nodes, calls, reloads, toasts, card, timers, asked, says;
const hidden = ['#image-engine-send', '#image-engine-delete', '#image-engine-confirm', '#image-engine-error', '#image-engine-job-retry'];
const node = selector => nodes[selector] || (nodes[selector] = {
    content: '', markup: false, disabled: '#image-engine-delete' === selector, value: '', runs: {},
    classes: new Set(hidden.includes(selector) ? ['d-none'] : ('#image-engine-job' === selector ? ['alert-warning'] : [])),
    text(t) { this.content = String(t); this.markup = false; return this; },
    html(t) { this.content = String(t); this.markup = true; return this; },
    toggleClass(name, on) { this.classes[on ? 'add' : 'delete'](name); return this; },
    prop(name, on) { this.disabled = on; return this; },
    val(v) { if (undefined === v) { return this.value; } this.value = v; return this; },
    on(event, run) { this.runs[event] = run; return this; },
    add(other) { return { prop: (name, on) => { this.prop(name, on); other.prop(name, on); } }; },
    modal() { return this; },
    data(name) {
        if ('started' === name) { return card ? card.started : undefined; }
        return 'i18n' !== name ? undefined : { '#image-engine-text': dialogI18n, '#image-engine-job': cardI18n }[selector];
    }
});
const $ = selector => node(selector);
$.each = (list, run) => list.forEach((item, i) => run(i, item));
$.map = (list, run) => list.map(run);
$.extend = Object.assign;
$.noop = () => {};
// fog.common.js: true from the click on a link until the new page is here.
let leaving = false;
$.pageLoading = () => leaving;
// As fog.common.js does it.
$.escapeHtml = str => (str ? String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;') : '');
const common = fs.readFileSync('packages/web/management/js/fog/fog.common.js', 'utf8');
new Function('$', common.slice(common.indexOf('$.apiErrorText = '), common.indexOf('$.notifyFromAPI = ')))($);
$.notifyFromAPI = res => { toasts.push(res); };
// The reloads that keep the message (#3922), also counted in reloads.
let kept = 0;
$.reloadKeepingToasts = () => { reloads++; kept++; };
// $.apiCall shows a toast for each answer, $.ajax shows none.
$.apiCall = (method, url, data, done) => {
    calls.push({ method, url, data, done: (err, answer) => { $.notifyFromAPI(answer); done(err, answer); } });
};
$.ajax = o => {
    calls.push({
        method: o.type, url: o.url, data: o.data,
        done: (err, answer) => (err ? o.error(Object.assign({ responseJSON: answer }, err)) : o.success(answer))
    });
};
const window = {
    location: { reload: () => { reloads++; } },
    confirm: question => { asked.push(question); return says; }
};
const document = { querySelector: selector => ('#image-engine-job' === selector ? card : null) };
// Loads the script on a page with a card (started is 0 or 1) or without one.
const load = started => {
    nodes = {};
    calls = [];
    toasts = [];
    asked = [];
    timers = [];
    reloads = 0;
    says = true;
    card = undefined === started ? null : { started };
    new Function('$', 'Common', 'window', 'document', 'setInterval', 'clearInterval', code)(
        $, { node: 'image', id: 7 }, window, document,
        (run, ms) => timers.push({ run, ms, on: true }), id => { timers[id - 1].on = false; }
    );
};
const tick = () => timers.filter(timer => timer.on).forEach(timer => timer.run());
// A browser gives no event to a control that is hidden or disabled.
const click = selector => {
    const button = node(selector);
    if (!button.disabled && !button.classes.has('d-none')) {
        button.runs.click({ preventDefault: () => {} });
    }
};
// Runs the handler all the same, as a script on the page could.
const force = selector => node(selector).runs.click({ preventDefault: () => {} });
const type = name => {
    const field = node('#image-engine-name');
    if (!field.disabled && !node('#image-engine-confirm').classes.has('d-none')) {
        field.value = name;
        field.runs.input();
    }
};
const ok = (call, answer) => calls[call].done(null, answer);
const fail = (call, status, body) => calls[call].done({ status }, body);
const subs = () => calls.map(call => call.url.replace('../management/index.php?node=image&sub=', ''));
const has = (selector, name) => node(selector).classes.has(name);
// What a list shows, as the reader sees it.
const items = selector => (node(selector).content.match(/<li>[\s\S]*?<\/li>/g) || []).map(item => item.slice(4, -5)
    .replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&amp;/g, '&'));

// ----- the dialog

const dialog = () => ({
    question: node('#image-engine-question').content,
    foldersText: node('#image-engine-folders-text').content,
    folders: items('#image-engine-folders'),
    generations: node('#image-engine-generations').content,
    warnings: items('#image-engine-warnings'),
    schedules: items('#image-engine-schedules'),
    notChecked: node('#image-engine-not-checked').content,
    error: has('#image-engine-error', 'd-none') ? null : node('#image-engine-error').content,
    send: !has('#image-engine-send', 'd-none'),
    remove: !has('#image-engine-delete', 'd-none'),
    named: !has('#image-engine-confirm', 'd-none'),
    on: !node('#image-engine-delete').disabled
});
const withData = extra => Object.assign({
    from: 'partclone', to: 'wim', fromName: 'Partclone', toName: 'WIM (WinPE)', name: 'Win11', allowed: true, token: 'tok',
    refusals: [], warnings: ['A WIM image needs HTTPS.'], schedules: ['night'], notChecked: ['node4'], hasData: true,
    willDelete: [{ node: 'node1', folder: '/images/win11', outside: false }, { node: 'node5', folder: '/data/win11', outside: true }],
    generations: [2, 3]
}, extra);
const open = extra => {
    load();
    click('#image-engine-change');
    ok(0, withData(extra));
};
const full = {
    question: 'Change Win11 from Partclone to WIM (WinPE)? FOG first deletes the files.',
    foldersText: dialogI18n.folders,
    folders: ['/images/win11 on node1', '/data/win11 on node5 (this storage node is not in a storage group of the image)'],
    generations: 'FOG deletes these archived generations: 2, 3',
    warnings: dialogI18n.deleteNotes.concat([dialogI18n.reset, dialogI18n.unsaved, 'A WIM image needs HTTPS.']),
    schedules: ['night'], notChecked: 'Not checked: node4.', error: null, send: false, remove: true, named: true, on: false
};
const bare = {
    question: '', foldersText: '', folders: [], generations: '', warnings: [], schedules: [], notChecked: '', error: null,
    send: false, remove: false, named: false, on: false
};

open();
same('the dialog of an image with data', full, dialog());
same('a preview with data shows no toast', [], toasts);
open({ generations: [] });
same('no generation: no text for them', Object.assign({}, full, { generations: '' }), dialog());
open({ willDelete: [] });
same('only generations: no text for folders', Object.assign({}, full, { foldersText: '', folders: [] }), dialog());
open({ hasData: false, willDelete: [], generations: [] });
same('no data: the dialog and the button of today', Object.assign({}, full, {
    question: 'No data: Win11 from Partclone to WIM (WinPE)?', foldersText: '', folders: [], generations: '',
    warnings: full.warnings.slice(3), send: true, remove: false, named: false
}), dialog());
force('#image-engine-delete');
same('no data: the delete button posts nothing, even when its handler runs', 1, calls.length);
open({ allowed: false, token: '', hasData: true, refusals: [{ code: 'protected', text: 'Protected.' }] });
same('a refused preview offers no delete', [false, false, false, [], dialogI18n.refused],
    [dialog().remove, dialog().named, dialog().send, dialog().folders, dialog().question]);

// The typed name.
open();
for (const [name, on] of [['', false], ['W', false], ['win11', false], ['Win11 x', false], ['Win11', true], ['Win1', false], ['  Win11 ', true]]) {
    type(name);
    same('typed ' + JSON.stringify(name) + ': the button is ' + (on ? 'on' : 'off'), on, dialog().on);
}
type('Win1');
force('#image-engine-delete');
same('another name posts nothing, even when the handler runs', 1, calls.length);
type(' Win11');
click('#image-engine-delete');
same('the delete button posts the token, the consent and the name',
    ['post', '../management/index.php?node=image&sub=changeengine',
        { imageid: 7, engine: 'wim', token: 'tok', deletedata: 1, confirmname: ' Win11' }],
    [calls[1].method, calls[1].url, calls[1].data]);
type('Win11');
click('#image-engine-delete');
same('a second click posts nothing, also after more typing', 2, calls.length);
node('#image-engine-modal').runs['hidden.bs.modal']();
ok(1, { job: {} });
same('the start loads the page again, also when the dialog is closed', [1, 1], [reloads, toasts.length]);
open();
type('Win11');
click('#image-engine-delete');
fail(1, 409, { error: 'The image changed.' });
same('a refused start shows only the text of the server, and no load', [Object.assign({}, bare, { error: 'The image changed.' }), 0], [dialog(), reloads]);
click('#image-engine-change');
ok(2, withData());
same('the next preview starts with an empty name that can be typed', [full, '', false],
    [dialog(), node('#image-engine-name').value, node('#image-engine-name').disabled]);
type('Win11');
node('#image-engine-modal').runs['hidden.bs.modal']();
same('a closed dialog shows nothing, and its button is off', bare, dialog());

// Names are text.
const evil = '<b>x</b> {node} {to} $& "q"';
open({ name: evil, willDelete: [{ node: evil, folder: '/images/' + evil, outside: true }] });
same('an image, node and folder name is text, its braces too', [
    'Change ' + evil + ' from Partclone to WIM (WinPE)? FOG first deletes the files.', false,
    ['/images/' + evil + ' on ' + evil + ' (this storage node is not in a storage group of the image)'], false
], [dialog().question, node('#image-engine-question').markup, dialog().folders, node('#image-engine-folders').content.includes('<b>')]);
type(evil);
same('and it can be typed', true, dialog().on);

// ----- the card

const shown = () => ({
    title: node('#image-engine-job-title').content, step: node('#image-engine-job-step').content,
    message: node('#image-engine-job-message').content, by: node('#image-engine-job-by').content,
    updated: node('#image-engine-job-updated').content, red: has('#image-engine-job', 'alert-danger'),
    yellow: has('#image-engine-job', 'alert-warning'), retry: !has('#image-engine-job-retry', 'd-none'),
    on: !node('#image-engine-job-cancel').disabled && !node('#image-engine-job-retry').disabled
});
const status = (job, extra) => Object.assign({
    job: Object.assign({
        from: 'partclone', to: 'wim', state: 'files', started: true, message: 'FOG deletes.', needsHelp: false,
        createdBy: 'al', created: 'raw', updated: 'raw', canRetry: false, canCancel: true
    }, job),
    fromName: 'Partclone', toName: 'WIM (WinPE)', created: '10:00', updated: '10:05'
}, extra);
const stopped = { state: 'failed', needsHelp: true, canRetry: true, message: 'Files came back.' };
const drawn = {
    title: 'Imaging engine change: Partclone to WIM (WinPE)', step: 'Deleting files', message: 'FOG deletes.', by: 'Started by al, 10:00',
    updated: 'Last change: 10:05', red: false, yellow: true, retry: false, on: true
};
const red = Object.assign({}, drawn, { step: 'Stopped', message: 'Files came back.', red: true, yellow: false, retry: true });

load();
tick();
same('no card: no timer and no request', [0, 0], [timers.length, calls.length]);
load(0);
const blank = shown();
same('a card: one timer of 10 seconds, and no request yet', [[10000], 0], [timers.map(timer => timer.ms), calls.length]);
tick();
same('it asks enginestatus, with imageid and no id', [1, 'post', '../management/index.php?node=image&sub=enginestatus', { imageid: 7 }],
    [calls.length, calls[0].method, calls[0].url, calls[0].data]);
tick();
same('no second request while one is open', 1, calls.length);
ok(0, status());
same('the answer is drawn, with no toast', [drawn, []], [shown(), toasts]);
leaving = true;
tick();
leaving = false;
same('no request while the next page loads', 1, calls.length);
for (const [state, step] of Object.entries(cardI18n.steps)) {
    tick();
    ok(calls.length - 1, status({ state }));
    same('the step of ' + state, step, shown().step);
}
tick();
ok(calls.length - 1, status(stopped));
same('a stopped job is red, and shows Retry', red, shown());
tick();
ok(calls.length - 1, status());
same('and back', drawn, shown());
tick();
ok(calls.length - 1, status({ created: '', updated: '', createdBy: '' }, { created: '', updated: '' }));
same('no times: no lines for them', ['', ''], [shown().by, shown().updated]);
tick();
ok(calls.length - 1, status({ message: evil, createdBy: evil }));
same('a message and a user name are text', [evil, 'Started by ' + evil + ', 10:00', false, false],
    [shown().message, shown().by, node('#image-engine-job-message').markup, node('#image-engine-job-by').markup]);

// A failed poll.
load(0);
for (const [what, answer] of [
    ['a 500', () => fail(calls.length - 1, 500, { error: 'An internal error occurred.' })],
    ['a 401 of a user who is signed out', () => fail(calls.length - 1, 401, { error: 'Sign in.' })],
    ['a lost connection', () => fail(calls.length - 1, 0, undefined)],
    ['a sign-in page in place of JSON', () => ok(calls.length - 1, '<html>Sign in</html>')],
    ['JSON with no job key', () => ok(calls.length - 1, { error: 'Sign in.' })]
]) {
    const before = calls.length;
    tick();
    answer();
    same(what + ' changes nothing: no text, no toast, no load', [blank, [], 0], [shown(), toasts, reloads]);
    same(what + ': one request for each poll', before + 1, calls.length);
}
tick();
ok(calls.length - 1, status());
same('the next poll draws again', drawn, shown());

// The job is gone.
tick();
ok(calls.length - 1, { job: null });
same('no job any more: the page is loaded again', [1, drawn], [reloads, shown()]);
const last = calls.length;
tick();
same('once, and no poll starts while it loads', [1, last], [reloads, calls.length]);

// The card is gone.
load(0);
card = null;
tick();
same('the card is gone: no request', 0, calls.length);
load(0);
const first = card;
card = { started: 0 };
tick();
same('the card of another page: no request', 0, calls.length);
card = first;
tick();
card = { started: 0 };
ok(0, { job: null });
same('an answer after the page changed loads nothing', 0, reloads);
card = first;
tick();
card = null;
ok(1, status());
same('and draws nothing', blank, shown());

// Retry.
const stop = started => {
    load(started);
    tick();
    ok(0, status(Object.assign({ started: !!started }, stopped)));
};
stop(1);
says = false;
click('#image-engine-job-retry');
same('Retry asks first, and No posts nothing', [[cardI18n.retry], 1], [asked, calls.length]);
says = true;
click('#image-engine-job-retry');
same('Yes posts retryengine', ['retryengine', { imageid: 7 }], [subs()[1], calls[1].data]);
same('the buttons are off while it runs', false, shown().on);
click('#image-engine-job-retry');
click('#image-engine-job-cancel');
tick();
same('no second click and no poll while it runs', 2, calls.length);
ok(1, status({ state: 'queued', message: 'FOG starts.' }));
same('its answer is drawn, with its toast and no load', [Object.assign({}, drawn, { step: 'Waiting to start', message: 'FOG starts.' }), 1, 0],
    [shown(), toasts.length, reloads]);
tick();
same('and the poll goes on', 'enginestatus', subs()[2]);
stop(1);
click('#image-engine-job-retry');
fail(1, 409, { error: 'This change is not stopped.' });
same('a refused retry keeps the card, and shows the toast', [red, [{ error: 'This change is not stopped.' }], 0], [shown(), toasts, reloads]);
tick();
same('the poll goes on after a refused retry', 'enginestatus', subs()[2]);

// A late answer: the poll was asked before the click.
for (const late of ['before', 'after']) {
    stop(1);
    tick();
    click('#image-engine-job-retry');
    const answers = [() => ok(1, status(stopped)), () => ok(2, status({ state: 'queued' }))];
    ('before' === late ? answers : answers.reverse()).forEach(answer => answer());
    same('a poll that answers ' + late + ' the retry does not draw over it', ['Waiting to start', false], [shown().step, shown().retry]);
}
stop(1);
tick();
click('#image-engine-job-retry');
ok(1, { job: null });
same('nor does it load the page', 0, reloads);
tick();
same('and no poll starts while the retry is open', 3, calls.length);

stop(1);
const before = shown();
click('#image-engine-job-retry');
ok(1, {});
same('a retry answer with no job changes nothing', [before, 0], [shown(), reloads]);

// Cancel.
load(1);
says = false;
click('#image-engine-job-cancel');
same('the question of a page whose job deleted files', [cardI18n.cancelStarted], asked);
load(0);
says = false;
click('#image-engine-job-cancel');
tick();
ok(0, status());
click('#image-engine-job-cancel');
same('the question follows the poll', [cardI18n.cancel, cardI18n.cancelStarted], asked);
same('No posts nothing', 1, calls.length);
says = true;
click('#image-engine-job-cancel');
same('Yes posts cancelengine', ['cancelengine', { imageid: 7 }], [subs()[1], calls[1].data]);
fail(1, 409, { error: 'Try again in a minute.' });
same('a refused cancel keeps the card and its button', [drawn, 0, 1], [shown(), reloads, toasts.length]);
click('#image-engine-job-cancel');
ok(2, { state: 0, deleted: false });
tick();
same('a cancel loads the page again, once', [1, 3], [reloads, calls.length]);
// The start and the cancel keep their message. A poll that finds no job does not.
same('the reloads after a message keep it', 2, kept);

if (fails.length) {
    console.error('FAIL:\n  - ' + fails.join('\n  - '));
    process.exit(1);
}
console.log('ok  the engine change with a delete: the dialog and the card');
JS
