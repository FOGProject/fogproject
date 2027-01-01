#!/bin/sh
# The WIM File tab of an image (#3619), run in node with the shipped script:
#  - a save of another path shows the new folder and clears the old editions;
#  - Read file shows the folder of its answer;
#  - the reason of a refusal stays until the next Read file or Import;
#  - an answer from before the save of another path is dropped;
#  - Import sends the fileId of the file that was read;
#  - New image from this edition (#3571) needs a name and an edition, sends the
#    same fileId, and draws the new image in the list;
#  - an import shows the size on server, with no reload (#3730);
#  - an import shows its field and button, and a path with no import hides them;
#  - another file or path says that each image of the list needs a choice.
#
# Usage: sh tests/wim-file-tab-js.test.sh
# Exit status 0 = pass or skip, 1 = fail.
if ! command -v node >/dev/null 2>&1; then
    echo "SKIP the WIM File tab: node is not installed"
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
const part = (start, end) => js.slice(js.indexOf(start), js.indexOf(end, js.indexOf(start)));
const code = part('$.registerGeneralTab({', "$('.imagepath-input')") + part('var wimTable = ', '// ------');

// One object for each selector, with the calls that the script makes.
const nodes = {};
const node = selector => nodes[selector] || (nodes[selector] = {
    value: '', hidden: false, disabled: false, clicks: [],
    text(t) { if (undefined === t) { return this.value; } this.value = String(t); return this; },
    html(t) { this.value = t; return this; },
    val(t) { return this.text(t); },
    append(t) { this.value += t; return this; },
    toggleClass(name, on) { this.hidden = on; return this; },
    removeClass() { this.hidden = false; return this; },
    prop(name, on) { this.disabled = on; return this; },
    add(other) { return { prop: (name, on) => { this.prop(name, on); other.prop(name, on); } }; },
    on(event, run) { this.clicks.push(run); return this; },
    data: () => ({ uses: 'uses index %d', none: 'no file', again: 'choose again' }),
    // The first edition that can be selected is the one in use.
    find: selector2 => ('tbody' === selector2 ? node('#image-wim-table' === selector ? 'tbody' : selector + ' tbody')
        : { val: () => (/value="(\d+)"[^>]* checked/.exec(node('tbody').value) || [])[1] })
});
let general;
let answer;
const $ = selector => node(selector);
$.registerGeneralTab = o => { general = o; };
$.each = (list, run) => list.forEach((item, i) => run(i, item));
$.extend = Object.assign;
$.escapeHtml = t => String(t).replace(/</g, '&lt;');
$.trim = t => String(t).trim();
const common = fs.readFileSync('packages/web/management/js/fog/fog.common.js', 'utf8');
const helper = common.indexOf('$.apiErrorText = ');
new Function('$', common.slice(helper, common.indexOf('\n};', helper) + 3))($);
$.apiCall = (method, url, data, done) => {
    same('the old reason goes when a call starts', [true, ''], [node('#image-wim-error').hidden, node('#image-wim-error').value]);
    done(...answer);
};
new Function('$', 'Common', 'opts', code)($, { node: 'image', id: 1 }, {});
const click = selector => node(selector).clicks[0]({ preventDefault: () => {} });
const tab = () => ({
    folder: node('#image-wim-place code').value,
    node: node('#image-wim-place strong').value,
    placed: !node('#image-wim-place').hidden,
    noPlace: node('#image-wim-no-place').hidden ? null : node('#image-wim-no-place').value,
    status: node('#image-wim-status').value,
    editions: node('tbody').value.split('<tr>').length - 1,
    canImport: !node('#image-wim-import').disabled,
    error: node('#image-wim-error').hidden ? null : node('#image-wim-error').value
});
const read = (folder, index) => [null, {
    folder, nodeName: 'node1', index,
    editions: [1, 2].map(i => ({ index: i, name: 'Windows', edition: 'Pro', arch: 'x86_64', size: '1', refusal: '' }))
}];
const refused = text => [{ status: 409 }, { title: 'Read WIM File Failed', error: text }];

const old = { folder: '/images/old', node: 'node1', placed: true, noPlace: null, status: 'uses index 2', editions: 2, canImport: true, error: null };
answer = read('/images/old', 2);
click('#image-wim-read');
same('Read file shows the folder of its answer', old, tab());

general.onSuccess({ msg: 'ok' });
same('a save with no WIM answer changes nothing', old, tab());
general.onSuccess({ wimFile: { folder: '/images/old', nodeName: 'node1', error: '', index: 2 } });
same('a save with the same folder keeps the editions', old, tab());
const moved = Object.assign({}, old, { folder: '/images/new', status: 'no file', editions: 0, canImport: false });
general.onSuccess({ wimFile: { folder: '/images/new', nodeName: 'node1', error: '', index: 0 } });
same('a save of another path', moved, tab());
same('a new image needs an import: its field and button go', true, node('.image-wim-imported').hidden);

answer = refused('dism /Export-Image');
click('#image-wim-read');
same('the reason of a refusal is on the tab', Object.assign({}, moved, { error: 'dism /Export-Image' }), tab());
answer = read('/images/new', 0);
click('#image-wim-read');
same('the next Read file clears it', [null, 2], [tab().error, tab().editions]);
answer = refused('busy');
click('#image-wim-import');
same('a refused Import says why, and keeps the editions', ['busy', 2], [tab().error, tab().editions]);
answer = [{ status: 500 }, { error: 'Internal <b>.', code: 'server.internal', instance: 'urn:fog:request:0123abcd0123abcd0123abcd0123abcd' }];
click('#image-wim-import');
same('an internal error shows its reference (#4617)', 'Internal <b>.\nReference: 0123abcd0123abcd0123abcd0123abcd', tab().error);
const size = node('#image-note-srvsize, #image-info-srvsize');
same('a refused Import and a Read file keep the size on server', '', size.value);
answer = [null, { index: 1, serverSize: '4.43 GiB' }];
click('#image-wim-import');
same('the next Import clears it', [null, 'uses index 1'], [tab().error, tab().status]);
same('an Import shows the size on server that it stored, in both places', '4.43 GiB', size.value);
same('an Import shows the field and the button for a new image', false, node('.image-wim-imported').hidden);
answer = [{ status: 500 }, undefined];
click('#image-wim-read');
same('an answer with no text shows none', null, tab().error);

// New image from this edition.
const again = node('.image-wim-again');
const canMake = () => !node('#image-wim-new').disabled;
const type = name => { node('#image-wim-name').val(name); node('#image-wim-name').clicks[0](); };
node('#image-wim-editions').hidden = true;
answer = read('/images/new', 2);
answer[1].fileId = 'def';
again.text('');
click('#image-wim-read');
same('no new image without a name', false, canMake());
type('  ');
same('a name of spaces is no name', false, canMake());
type('Win11 <Pro>');
same('a name and an edition are enough', [true, ''], [canMake(), again.value]);
answer = refused('An image already exists with this name!');
click('#image-wim-new');
same('a refused new image says why, and keeps the name', ['An image already exists with this name!', 'Win11 <Pro>', true, true],
    [tab().error, node('#image-wim-name').value, canMake(), node('#image-wim-editions').hidden]);
let sent;
const plain = $.apiCall;
$.apiCall = (method, url, data, done) => {
    sent = [url, data];
    same('all the buttons are disabled while a call runs', [true, true, true],
        ['#image-wim-read', '#image-wim-import', '#image-wim-new'].map(selector => node(selector).disabled));
    plain(method, url, data, done);
};
answer = [null, { id: 12, name: 'Win11 <Pro>', index: 2 }];
click('#image-wim-new');
same('a new image sends the index, the name and the fileId', ['../management/index.php?node=image&sub=createwimedition', { imageid: 1, index: 2, name: 'Win11 <Pro>', fileId: 'def' }], sent);
same('the list gets the new image, with its name escaped, and the name field is empty',
    [false, true, true, '', false],
    [node('#image-wim-editions').hidden, node('#image-wim-editions tbody').value.includes('id=12">Win11 &lt;Pro></a>'),
        node('#image-wim-read').disabled === false, node('#image-wim-name').value, canMake()]);
same('the image is current, so nothing asks for a choice', '', again.value);
$.apiCall = plain;
answer = [null, { index: 1 }];
click('#image-wim-import');
same('an import says that each image needs a choice', 'choose again', again.value);
again.text('');
general.onSuccess({ wimFile: { folder: '/images/new', nodeName: 'node1', error: '', index: 1 } });
same('a save that keeps the import does not', '', again.value);
type('Win11 Home');
general.onSuccess({ wimFile: { folder: '/images/next', nodeName: 'node1', error: '', index: 0 } });
same('a save of another path does, and makes no new image', ['choose again', false], [again.value, canMake()]);

// The answers that come late. held = the callbacks of the calls that run.
const held = [];
const now = $.apiCall;
$.apiCall = (method, url, data, done) => { held.push([data, done]); };
const answerOf = (i, args) => held[i][1](...args);
const place = (folder, index) => ({ wimFile: { folder, nodeName: 'node1', error: '', index } });
general.onSuccess(place('/images/old', 0));
click('#image-wim-read');
general.onSuccess(place('/images/new', 0));
const free = { folder: '/images/new', node: 'node1', placed: true, noPlace: null, status: 'no file', editions: 0, canImport: false, error: null };
answerOf(0, read('/images/old', 2));
same('a Read file answer from before the save of a path is dropped', free, tab());
same('and Read file can be clicked again', false, node('#image-wim-read').disabled);
click('#image-wim-read');
general.onSuccess(place('/images/newer', 0));
answerOf(1, refused('the old folder'));
same('a late refusal is dropped too', Object.assign({}, free, { folder: '/images/newer' }), tab());
click('#image-wim-read');
const first = read('/images/newer', 2);
first[1].fileId = 'abc';
answerOf(2, first);
click('#image-wim-import');
same('Import sends the fileId of the file that was read',
    { imageid: 1, index: '2', fileId: 'abc' },Object.assign({}, held[3][0], { index: String(held[3][0].index) }));
general.onSuccess(place('/images/last', 0));
answerOf(3, [null, { index: 2 }]);
same('a late Import answer is dropped', Object.assign({}, free, { folder: '/images/last' }), tab());
click('#image-wim-read');
general.onSuccess(place('/images/last', 0));
answerOf(4, read('/images/last', 2));
same('a save that keeps the folder drops no answer', ['uses index 2', 2, true], [tab().status, tab().editions, tab().canImport]);
// A new image is made, whatever the folder is now. It needs a choice only when
// the import is gone. [the folder of the save, its index, needs a choice]
let call = 5;
[['/images/last', 0, true], ['/images/again', 2, false], ['/images/other', 0, true]].forEach(([folder, index, again]) => {
    click('#image-wim-read');
    answerOf(call++, read(tab().folder, 2));
    type('Late');
    click('#image-wim-new');
    node('#image-wim-editions tbody').value = '';
    general.onSuccess(place(folder, index));
    answerOf(call++, [null, { id: 13, name: 'Late', index: 2 }]);
    const list = node('#image-wim-editions tbody').value;
    same('a late new image is in the list: ' + folder, [true, again, ''],
        [list.includes('id=13">Late</a>'), list.includes('choose again'), node('#image-wim-name').value]);
});
same('and the tab keeps the new folder', Object.assign({}, free, { folder: '/images/other' }), tab());
click('#image-wim-read');
answerOf(call++, read('/images/other', 2));
type('Late');
click('#image-wim-new');
node('#image-wim-editions tbody').value = '';
general.onSuccess(place('/images/end', 0));
answerOf(call++, refused('no imported file'));
same('a late refusal of a new image is shown, and makes no row', ['no imported file', '', 'Late'],
    [tab().error, node('#image-wim-editions tbody').value, node('#image-wim-name').value]);
$.apiCall = now;

general.onSuccess({ wimFile: { folder: '', nodeName: '', error: 'no node', index: 0 } });
same('no place: the reason is shown for the folder', [false, 'no node'], [tab().placed, tab().noPlace]);

if (fails.length) {
    console.error('FAIL:\n  - ' + fails.join('\n  - '));
    process.exit(1);
}
console.log('ok  the WIM File tab');
JS
