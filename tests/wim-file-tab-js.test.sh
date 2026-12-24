#!/bin/sh
# The WIM File tab of an image (#3619), run in node with the shipped script:
#  - a save of another path shows the new folder and clears the old editions;
#  - Read file shows the folder of its answer;
#  - the reason of a refusal stays until the next Read file or Import;
#  - an answer from before the save of another path is dropped;
#  - Import sends the folder and the size of the file that was read.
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
    toggleClass(name, on) { this.hidden = on; return this; },
    prop(name, on) { this.disabled = on; return this; },
    add(other) { return { prop: (name, on) => { this.prop(name, on); other.prop(name, on); } }; },
    on(event, run) { this.clicks.push(run); return this; },
    data: () => ({ uses: 'uses index %d', none: 'no file' }),
    // The first edition that can be selected is the one in use.
    find: selector2 => ('tbody' === selector2 ? node('tbody')
        : { val: () => (/value="(\d+)"[^>]* checked/.exec(node('tbody').value) || [])[1] })
});
let general;
let answer;
const $ = selector => node(selector);
$.registerGeneralTab = o => { general = o; };
$.each = (list, run) => list.forEach((item, i) => run(i, item));
$.extend = Object.assign;
$.escapeHtml = String;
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

answer = refused('dism /Export-Image');
click('#image-wim-read');
same('the reason of a refusal is on the tab', Object.assign({}, moved, { error: 'dism /Export-Image' }), tab());
answer = read('/images/new', 0);
click('#image-wim-read');
same('the next Read file clears it', [null, 2], [tab().error, tab().editions]);
answer = refused('busy');
click('#image-wim-import');
same('a refused Import says why, and keeps the editions', ['busy', 2], [tab().error, tab().editions]);
answer = [null, { index: 1 }];
click('#image-wim-import');
same('the next Import clears it', [null, 'uses index 1'], [tab().error, tab().status]);
answer = [{ status: 500 }, undefined];
click('#image-wim-read');
same('an answer with no text shows none', null, tab().error);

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
first[1].fileBytes = 77;
answerOf(2, first);
click('#image-wim-import');
same('Import sends the folder and the size of the file that was read',
    { imageid: 1, index: '2', folder: '/images/newer', fileBytes: 77 }, Object.assign({}, held[3][0], { index: String(held[3][0].index) }));
general.onSuccess(place('/images/last', 0));
answerOf(3, [null, { index: 2 }]);
same('a late Import answer is dropped', Object.assign({}, free, { folder: '/images/last' }), tab());
click('#image-wim-read');
general.onSuccess(place('/images/last', 0));
answerOf(4, read('/images/last', 2));
same('a save that keeps the folder drops no answer', ['uses index 2', 2, true], [tab().status, tab().editions, tab().canImport]);
$.apiCall = now;

general.onSuccess({ wimFile: { folder: '', nodeName: '', error: 'no node', index: 0 } });
same('no place: the reason is shown for the folder', [false, 'no node'], [tab().placed, tab().noPlace]);

if (fails.length) {
    console.error('FAIL:\n  - ' + fails.join('\n  - '));
    process.exit(1);
}
console.log('ok  the WIM File tab');
JS
