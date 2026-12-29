#!/bin/sh
# The card that moves the current image to another storage pool (#3128), run in
# node with the shipped script.
#  - the page open and Refresh ask for the status with no message;
#  - a start, a cancel and a retry show their message;
#  - the start button is off while a move is active, and with no target;
#  - a refused start turns the button on again;
#  - an answer after the page changed draws nothing.
#
# Usage: sh tests/image-move-js.test.sh
# Exit status 0 = pass or skip, 1 = fail.
if ! command -v node >/dev/null 2>&1; then
    echo "SKIP the move of the current image: node is not installed"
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
const start = js.indexOf("var move = $('#image-move-panel')"), end = js.indexOf('// ------', start);
if (start < 0 || end < 0) {
    console.error('FAIL: the move of the current image is not in fog.image.edit.js');
    process.exit(1);
}
const code = js.slice(start, end);

let nodes, calls, isHere;
const list = items => ({
    length: items.length, 0: items[0],
    text(t) { items.forEach(i => { i.content = t; }); return this; },
    val() { return items[0].value; },
    prop(name, on) { items.forEach(i => { i[name] = on; }); return this; },
    toggleClass(name, on) { items.forEach(i => { i.hidden = on; }); return this; },
    add(other) { return list(items.concat(other.items)); },
    on(event, run) { items.forEach(i => { i.runs[event] = run; }); return this; },
    items
});
const node = selector => nodes[selector] || (nodes[selector] = { content: '', value: '', disabled: false, hidden: false, runs: {} });
const $ = selector => list([node(selector)]);
$.extend = Object.assign;
$.apiCall = (method, url, data, done, processData, quiet) => {
    calls.push({ method, sub: url.split('&sub=')[1], data, done, quiet: !!quiet });
};
const load = () => {
    nodes = {};
    calls = [];
    isHere = true;
    new Function('$', 'Common', 'document', code)($, { id: 7 }, { body: { contains: () => isHere } });
};
const status = extra => Object.assign({ text: '', reason: '', active: false, retry: false, cancel: '' }, extra);
const click = selector => {
    const button = node(selector);
    if (!button.disabled && !button.hidden) {
        button.runs.click.call(button);
    }
};
const choose = value => {
    node('#image-move-target').value = value;
    node('#image-move-target').runs.change();
};
const last = () => calls[calls.length - 1];
const said = () => [last().method, last().sub, last().data, last().quiet];
const isOff = () => node('#image-move-start').disabled;

load();
same('the page open asks for the status, with no message', ['post', 'currentmovestatus', { imageid: 7 }, true], said());
choose('3:52');
same('no start before the first answer', true, isOff());
last().done(null, status());
same('a target and no move: the start is on', false, isOff());
choose('');
same('no target: the start is off', true, isOff());
click('#image-move-refresh');
same('Refresh asks with no message', ['post', 'currentmovestatus', { imageid: 7 }, true], said());
last().done(null, status());

choose('3:52');
click('#image-move-start');
same('a start shows its message', ['post', 'movecurrent', { imageid: 7, nodeid: '3', poolid: '52' }, false], said());
same('the start is off while it runs', true, isOff());
last().done({ status: 409 }, { error: 'Refused.' });
same('a refused start turns the button on again', false, isOff());
click('#image-move-start');
last().done(null, status({ text: 'Waiting', active: true, cancel: 'Cancel the move' }));
same('an active move: the start is off, and Cancel is there', [true, 'Waiting', 'Cancel the move', false, true],
    [isOff(), node('#image-move-status').content, node('#image-move-cancel').content, node('#image-move-cancel').hidden, node('#image-move-retry').hidden]);
click('#image-move-cancel');
same('a cancel shows its message', ['post', 'cancelmove', { imageid: 7 }, false], said());
last().done(null, status({ text: 'Failed', reason: 'Why', retry: true, cancel: 'Remove' }));
same('the reason is drawn', 'Why', node('#image-move-reason').content);
click('#image-move-retry');
same('a retry shows its message', ['post', 'retrymove', { imageid: 7 }, false], said());
isHere = false;
last().done(null, status({ text: 'Late' }));
same('an answer after the page changed draws nothing', 'Failed', node('#image-move-status').content);

if (fails.length) {
    console.error('FAIL:\n  - ' + fails.join('\n  - '));
    process.exit(1);
}
console.log('ok  the move of the current image');
JS
