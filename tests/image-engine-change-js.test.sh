#!/bin/sh
# The Change engine dialog of an image (#3690), run in node with the shipped
# script:
#  - a click opens the dialog and asks enginepreview, with imageid and no id;
#  - an allowed answer shows the question, the warnings, the schedules and the
#    send button, to each engine;
#  - a refused answer shows each refusal, and no send button;
#  - the nodes that were not checked are named in both cases;
#  - names and refusal texts come out as text, never as markup or a pattern;
#  - a late answer is dropped;
#  - a preview shows no toast, and an error of it shows one (#3773);
#  - Send posts once; success reloads the page; an error stays in the dialog.
#
# Usage: sh tests/image-engine-change-js.test.sh
# Exit status 0 = pass or skip, 1 = fail.
if ! command -v node >/dev/null 2>&1; then
    echo "SKIP the Change engine dialog: node is not installed"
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
const start = js.indexOf('var engineModal = ');
const end = js.indexOf('// ------', start);
if (start < 0 || end < 0) {
    console.error('FAIL: the Change engine block is not in fog.image.edit.js');
    process.exit(1);
}
const code = js.slice(start, end);
same('the block has no timer', false, /setTimeout|setInterval/.test(code));

// The texts that ImageManagement::_engineI18n() puts in data-i18n.
const i18n = {
    loading: 'Checking the image and the storage nodes...',
    toWim: 'Change the imaging engine of {name} from {from} to {to}? This image has no data. You must capture or import before you can deploy it.',
    toPartclone: 'Change the imaging engine of {name} from {from} to {to}? This image has no data. You must capture before you can deploy it.',
    reset: 'FOG resets the image manager, the compression, the WIM compression, the recovery partition option, the boot entry cleanup, the sizes and the architecture to their defaults. It revokes the boot PINs of this image and stops the copies of this image that other FOG servers make now.',
    unsaved: 'Unsaved changes on this page are lost.',
    schedules: 'These schedules cannot run with the new engine. They stay, and FOG refuses them:',
    notChecked: 'Not checked, because they are disabled: %s. Old files can still be there. Delete them before you enable the node again.',
    refused: 'FOG cannot change the engine of this image now:',
    failed: 'The server did not answer. Close this dialog and try again.'
};

// The page as PHP renders it, one object for each selector.
let nodes, calls, reloads, shown, toasts;
const node = selector => nodes[selector] || (nodes[selector] = {
    content: '', markup: false, disabled: false, runs: {},
    classes: new Set(['#image-engine-send', '#image-engine-error'].includes(selector) ? ['d-none'] : []),
    text(t) { if (undefined === t) { return this.content; } this.content = String(t); this.markup = false; return this; },
    html(t) { this.content = String(t); this.markup = true; return this; },
    toggleClass(name, on) { this.classes[on ? 'add' : 'delete'](name); return this; },
    prop(name, on) { this.disabled = on; return this; },
    on(event, run) { this.runs[event] = run; return this; },
    modal(what) { shown = 'show' === what; return this; },
    val: () => ('#internalErrorText' === selector ? 'Quote the reference.' : ''),
    data: name => ('i18n' === name ? i18n : undefined)
});
const $ = selector => node(selector);
$.each = (list, run) => list.forEach((item, i) => run(i, item));
$.map = (list, run) => list.map(run);
$.extend = Object.assign;
// As fog.common.js does it.
$.escapeHtml = str => (str ? String(str).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;') : '');
const common = fs.readFileSync('packages/web/management/js/fog/fog.common.js', 'utf8');
new Function('$', common.slice(common.indexOf('$.apiErrorText = '), common.indexOf('$.notifyFromAPI = ')))($);
$.notifyFromAPI = res => { toasts.push(res); };
$.reloadKeepingToasts = () => { reloads++; };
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
const window = { location: { reload: () => { reloads++; } } };
const load = () => {
    nodes = {};
    calls = [];
    toasts = [];
    reloads = 0;
    shown = false;
    new Function('$', 'Common', 'window', code)($, { node: 'image', id: 7 }, window);
};
// A browser gives no click to a button that is hidden or disabled.
const click = selector => {
    const button = node(selector);
    if (!button.disabled && !button.classes.has('d-none')) {
        button.runs.click({ preventDefault: () => {} });
    }
};
const open = () => click('#image-engine-change');
const close = () => {
    shown = false;
    node('#image-engine-modal').runs['hidden.bs.modal']();
};
const ok = (call, answer) => calls[call].done(null, answer);
// As the error callback of $.apiCall: the request object, then its JSON.
const fail = (call, body) => calls[call].done({ status: 409 }, body);

// What a list shows, as the reader sees it.
const items = selector => {
    const list = node(selector);
    return (list.content.match(/<li>[\s\S]*?<\/li>/g) || []).map(item => item.slice(4, -5)
        .replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&amp;/g, '&'));
};
const dialog = () => ({
    question: node('#image-engine-question').content,
    refusals: items('#image-engine-refusals'),
    warnings: items('#image-engine-warnings'),
    schedulesText: node('#image-engine-schedules-text').content,
    schedules: items('#image-engine-schedules'),
    notChecked: node('#image-engine-not-checked').content,
    error: node('#image-engine-error').classes.has('d-none') ? null : node('#image-engine-error').content,
    send: !node('#image-engine-send').classes.has('d-none'),
    enabled: !node('#image-engine-send').disabled
});
const empty = {
    question: '', refusals: [], warnings: [], schedulesText: '', schedules: [], notChecked: '', error: null,
    send: false, enabled: false
};
const loading = Object.assign({}, empty, { question: i18n.loading });
// In one pass, so a "{to}" in the name is not filled in.
const question = (text, name, from, to) => text.replace(/\{(name|from|to)\}/g, (all, key) => ({ name, from, to }[key]));
const allowed = extra => Object.assign({
    from: 'partclone', to: 'wim', fromName: 'Partclone', toName: 'WIM (WinPE)', name: 'Win11', allowed: true,
    token: 'a'.repeat(64), refusals: [], warnings: ['A WIM image needs HTTPS.'], schedules: [], notChecked: []
}, extra);
const refused = extra => allowed(Object.assign({
    allowed: false, token: '',
    refusals: [{ code: 'data', text: 'This image has data.' }, { code: 'task', text: 'This image has an active task.' }]
}, extra));
const not = names => i18n.notChecked.replace('%s', () => names);

load();
same('the send button is hidden before a click', false, dialog().send);
open();
same('a click opens the dialog', true, shown);
same('it shows the loading text, and no send button', loading, dialog());
same('it posts one request to enginepreview, with imageid and no id',
    [1, 'post', '../management/index.php?node=image&sub=enginepreview', { imageid: 7 }],
    [calls.length, calls[0].method, calls[0].url, calls[0].data]);
ok(0, allowed());
same('allowed to WIM', Object.assign({}, empty, {
    question: question(i18n.toWim, 'Win11', 'Partclone', 'WIM (WinPE)'),
    warnings: [i18n.reset, i18n.unsaved, 'A WIM image needs HTTPS.'],
    send: true, enabled: true
}), dialog());

same('an allowed preview shows no toast', [], toasts);

load();
open();
ok(0, allowed({
    from: 'wim', to: 'partclone', fromName: 'WIM (WinPE)', toName: 'Partclone', warnings: ['Image Type: Single Disk.']
}));
same('allowed to Partclone', Object.assign({}, empty, {
    question: question(i18n.toPartclone, 'Win11', 'WIM (WinPE)', 'Partclone'),
    warnings: [i18n.reset, i18n.unsaved, 'Image Type: Single Disk.'],
    send: true, enabled: true
}), dialog());

load();
open();
ok(0, allowed({ schedules: ['night', 'weekly'], notChecked: ['node2', 'node3'] }));
same('allowed with schedules: their text and names', [i18n.schedules, ['night', 'weekly']],
    [dialog().schedulesText, dialog().schedules]);
same('allowed with nodes that were not checked', [not('node2, node3'), true], [dialog().notChecked, dialog().send]);

load();
open();
ok(0, refused());
same('refused: its text, one item for each refusal, and no send button', Object.assign({}, empty, {
    question: i18n.refused, refusals: ['This image has data.', 'This image has an active task.']
}), dialog());
same('a refused preview shows no toast', [], toasts);
click('#image-engine-send');
node('#image-engine-send').runs.click({ preventDefault: () => {} });
same('a refused answer posts no change, even when the handler runs', 1, calls.length);

load();
open();
ok(0, refused({ notChecked: ['node2'] }));
same('refused with a node that was not checked', [not('node2'), false], [dialog().notChecked, dialog().send]);

// Escaping.
const evil = '<img src=x onerror=1> {to} $& "q"';
load();
open();
ok(0, allowed({ name: evil, schedules: [evil], notChecked: [evil], warnings: [evil] }));
same('a name in the question is as it is, its {to} too',
    [question(i18n.toWim, evil, 'Partclone', 'WIM (WinPE)'), false],
    [dialog().question, node('#image-engine-question').markup]);
same('a schedule and a warning are text', [[evil], evil], [dialog().schedules, dialog().warnings[2]]);
same('a node name is text, its $& too', [not(evil), false],
    [dialog().notChecked, node('#image-engine-not-checked').markup]);
same('no list holds markup of a name', false,
    ['#image-engine-schedules', '#image-engine-warnings'].some(s => node(s).content.includes('<img')));
load();
open();
ok(0, refused({ name: evil, refusals: [{ code: 'data', text: evil }], notChecked: [evil] }));
same('a refusal text is text', [[evil], false],
    [dialog().refusals, node('#image-engine-refusals').content.includes('<img')]);
same('a node name of a refused answer is text', not(evil), dialog().notChecked);
load();
open();
fail(0, { error: evil });
same('an error of the preview is text', [evil, false], [dialog().error, node('#image-engine-error').markup]);
same('and it shows its toast', [{ error: evil }], toasts);
load();
open();
fail(0, { code: 'server.internal', error: 'Quote instance.', detail: 'Quote instance.', instance: 'urn:fog:request:ab12ab12ab12ab12ab12ab12ab12ab12' });
same('an internal error shows the text for a page and the reference', 'Quote the reference.\nReference: ab12ab12ab12ab12ab12ab12ab12ab12', dialog().error);

load();
open();
fail(0, undefined);
same('an error with no text shows the fixed one, and no send button', [i18n.failed, false, false],
    [dialog().error, dialog().send, dialog().question === i18n.loading]);

load();
open();
ok(0, '<html>Sign in</html>');
same('a page in place of JSON is an error, with a toast', [i18n.failed, false, ['<html>Sign in</html>']],
    [dialog().error, dialog().send, toasts]);

// Late answers.
load();
open();
close();
ok(0, allowed({ schedules: ['night'], notChecked: ['node2'] }));
same('a preview answer after the dialog closed draws nothing', empty, dialog());
load();
open();
close();
fail(0, { error: 'late' });
same('a late error draws nothing', empty, dialog());
load();
open();
open();
ok(0, allowed({ name: 'first' }));
same('a second click makes the first answer stale', loading, dialog());
ok(1, allowed({ name: 'second' }));
same('the second answer is drawn', question(i18n.toWim, 'second', 'Partclone', 'WIM (WinPE)'), dialog().question);
fail(0, { error: 'first' });
same('and a stale error does not replace it', [null, true], [dialog().error, dialog().send]);

// Send.
load();
open();
ok(0, allowed({ token: 'tok' }));
click('#image-engine-send');
same('Send posts imageid, the new engine and the token',
    ['../management/index.php?node=image&sub=changeengine', { imageid: 7, engine: 'wim', token: 'tok' }],
    [calls[1].url, calls[1].data]);
same('the button is disabled while it runs', false, dialog().enabled);
click('#image-engine-send');
same('a second click posts nothing', 2, calls.length);
ok(1, { engine: 'wim' });
same('success reloads the page once, with the toast of the change', [1, [{ engine: 'wim' }]], [reloads, toasts]);

load();
open();
ok(0, allowed());
click('#image-engine-send');
close();
ok(1, { engine: 'wim' });
same('a change that ends after the dialog closed reloads the page too', 1, reloads);

load();
open();
ok(0, allowed());
click('#image-engine-send');
fail(1, { error: 'The image changed.' });
same('a failed change shows the text of the server, and no send button', ['The image changed.', false],
    [dialog().error, dialog().send]);
node('#image-engine-send').runs.click({ preventDefault: () => {} });
same('it does not reload, and posts no second change', [0, 2], [reloads, calls.length]);
close();
same('closing shows nothing of the older answer', empty, dialog());
open();
same('a new click shows only the loading text', loading, dialog());

load();
open();
ok(0, allowed({ schedules: ['night'], notChecked: ['node2'], token: 'old' }));
close();
open();
same('after a close, a new click shows nothing of the older answer', loading, dialog());
node('#image-engine-send').runs.click({ preventDefault: () => {} });
same('and the older token is not sent', 2, calls.length);
ok(1, refused());
same('the new answer has no schedules or nodes of the old one', ['', [], '', []],
    [dialog().schedulesText, dialog().schedules, dialog().notChecked, dialog().warnings]);

if (fails.length) {
    console.error('FAIL:\n  - ' + fails.join('\n  - '));
    process.exit(1);
}
console.log('ok  the Change engine dialog');
JS
