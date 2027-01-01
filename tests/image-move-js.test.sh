#!/bin/sh
# The card that moves the current image to another storage pool (#3128), run in
# node with the shipped script.
#  - the page open and the poll ask for the status with no message;
#  - the poll asks while the move runs, not for a stopped move or no move, and
#    it ends when the card is gone;
#  - a start, a cancel and a retry show their message;
#  - Cancel first asks with the text of the server, and asks again when the move
#    went on while the dialog was open;
#  - its buttons are "Close" and the name of the action, also after it asks again;
#  - why the last move kept the old files comes and goes with the answers;
#  - a cancel and a retry send which move the page showed;
#  - Cancel is off while FOG works on the files;
#  - the start button is off while a move is active, and with no target;
#  - a refused click asks what the move does now, and gives the buttons back;
#  - an answer from before a click, or after the page changed, draws nothing;
#  - the answer of a cancel stays when a later answer does not have it;
#  - the list is drawn again only when it changed.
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

let nodes, calls, isHere, isLoading, polls, table, dialogs;
const list = items => ({
    length: items.length, 0: items[0],
    text(t) { items.forEach(i => { i.content = t; }); return this; },
    html(t) { items.forEach(i => { i.content = t; i.drawn = (i.drawn || 0) + 1; }); return this; },
    val(v) { if (v === undefined) { return items[0].value; } items[0].value = v; return this; },
    attr(name) { return items[0][name]; },
    prop(name, on) { items.forEach(i => { i[name] = on; }); return this; },
    toggleClass(name, on) { items.forEach(i => { i.classes[name] = on; }); return this; },
    removeClass(name) { items.forEach(i => { i.classes[name] = false; }); return this; },
    add(other) { return list(items.concat(other.items)); },
    on(event, run) { items.forEach(i => { i.runs[event] = run; }); return this; },
    off(event) { items.forEach(i => { delete i.runs[event]; }); return this; },
    one(event, run) { return this.on(event, run); },
    find() { return list([table]); },
    DataTable: () => ({ ready: () => table.isReady, destroy: () => { table.isDestroyed = true; } }),
    items
});
const make = extra => Object.assign({ content: '', value: '', disabled: false, classes: {}, runs: {} }, extra);
const node = selector => nodes[selector] || (nodes[selector] = make());
const $ = selector => list([node(selector)]);
$.extend = Object.assign;
$.pageLoading = () => isLoading;
$.fn = { dataTable: { isDataTable: () => true } };
const ask = quiet => (method, url, data, done) => {
    calls.push({ method, sub: url.split('&sub=')[1], data, done, quiet });
};
$.apiCall = ask(false);
const engineQuiet = ask(true);
const load = () => {
    nodes = { '#image-move-panel': make({ 'data-places': 'A' }) };
    calls = [];
    polls = [];
    isHere = true;
    isLoading = false;
    dialogs = [];
    table = make({ isReady: true });
    new Function('$', 'Common', 'document', 'bootbox', 'engineQuiet', 'fogStartLists', 'setInterval', 'clearInterval', 'setTimeout', code)(
        $, { id: 7 }, { body: { contains: () => isHere } }, { confirm: box => { dialogs.push({ text: box.message, answer: box.callback, buttons: box.buttons, look: box.className }); } }, engineQuiet,
        () => { table.isStarted = true; }, (run, ms) => { polls.push({ run, ms }); return polls.length; },
        id => { polls[id - 1].isEnded = true; }, run => run()
    );
};
const none = { places: 'list A', options: 'pools A', placesKey: 'A', step: '', message: '', by: '', updated: '', cancel: '', close: 'Close it', confirm: '', shown: '', kept: '',
    needsHelp: false, canRetry: false, canCancel: false, isActive: false, isRunning: false };
const status = extra => Object.assign({}, none, extra);
const runs = extra => status(Object.assign({ step: 'Copies', cancel: 'Cancel move', confirm: 'Cancel the move?<br>/a/b', shown: 'one', canCancel: true, isActive: true, isRunning: true }, extra));
const isHidden = selector => !!node(selector).classes['d-none'];
const click = selector => {
    const button = node(selector);
    if (!button.disabled && !isHidden(selector)) {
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
const poll = () => { const before = calls.length; polls[0].run(); return calls.length - before; };
const quiet = ['post', 'currentmovestatus', { imageid: 7 }, true];

load();
same('the page open asks for the status, with no message', quiet, said());
choose('3:52');
same('no start before the first answer', true, isOff());
click('#image-move-cancel');
same('and no cancel, which would ask with no text', [1, 0], [calls.length, dialogs.length]);
same('no second question while the first has no answer', 0, poll());
last().done({ status: 500 });
same('a first request that fails is asked again', [5000, 1], [polls[0].ms, poll()]);
last().done(null, status());
same('a target and no move: the start is on', false, isOff());
same('no move: the card of the job is hidden, and no poll', [true, 0], [isHidden('#image-move-job'), poll()]);
same('no last end: its box is hidden', true, isHidden('#image-move-kept'));
choose('');
same('no target: the start is off', true, isOff());

choose('3:52');
click('#image-move-start');
same('a start shows its message', ['post', 'movecurrent', { imageid: 7, nodeid: '3', poolid: '52' }, false], said());
same('the start is off while it runs', true, isOff());
last().done({ status: 409 }, { error: 'Refused.' });
same('a refused start asks what the move does now', quiet, said());
last().done(null, status());
same('...and turns the button on again', false, isOff());
click('#image-move-start');
last().done(null, runs({ message: 'FOG tries again in a minute. Why', by: 'Started by a', updated: 'Last change: b' }));
same('an active move: the start is off, Cancel is there and Retry is not', [true, 'Cancel move', false, true],
    [isOff(), node('#image-move-cancel').content, isHidden('#image-move-cancel'), isHidden('#image-move-retry')]);
same('the card has the step, the reason, who and when', ['Copies', 'FOG tries again in a minute. Why', 'Started by a', 'Last change: b', false],
    ['step', 'message', 'by', 'updated'].map(part => node('#image-move-' + part).content).concat(isHidden('#image-move-job')));
same('the list did not change, so it is not drawn', undefined, node('#image-move-places').drawn);

same('a move that runs: the poll asks', [1, quiet], [poll(), said()]);
same('...and the buttons still work', false, node('#image-move-cancel').disabled);
// A long folder name must break.
const box = text => '<div class="text-break">' + text + '</div>';
const dialog = () => dialogs[dialogs.length - 1];
last().done(null, runs({ canCancel: false }));
click('#image-move-cancel');
same('FOG works on the files: Cancel is there and off', [true, false, 0],
    [node('#image-move-cancel').disabled, isHidden('#image-move-cancel'), dialogs.length]);
poll();
last().done(null, runs());
click('#image-move-cancel');
const before = calls.length;
dialog().answer(false);
same('Cancel asks with the text of the server, and a No sends nothing', [box('Cancel the move?<br>/a/b'), before], [dialog().text, calls.length]);
const buttons = commit => ({ cancel: { label: 'Close it', className: 'btn-outline-secondary float-start' }, confirm: { label: commit, className: 'btn-danger' } });
same('the buttons say what they do, and no one is a second Cancel', buttons('Cancel move'), dialog().buttons);
// The style of a dialog sets the color of its button, so btn-danger alone is blue.
same('the button is red', 'modal-danger', dialog().look);
click('#image-move-cancel');
poll();
last().done(null, runs({ cancel: 'Keep the old files', confirm: 'Keep the old files?<br>/a/b', shown: 'two' }));
same('the open dialog keeps its button', buttons('Cancel move'), dialog().buttons);
dialog().answer(true);
same('the move went on while the dialog was open: it asks again, with the new button, and sends nothing',
    ['currentmovestatus', 3, box('Keep the old files?<br>/a/b'), buttons('Keep the old files')], [last().sub, dialogs.length, dialog().text, dialog().buttons]);
poll();
last().done(null, status());
dialog().answer(true);
same('the move ended while the dialog was open: nothing is sent', ['currentmovestatus', 3], [last().sub, dialogs.length]);
choose('3:52');
click('#image-move-start');
last().done(null, runs());
// Another user changed the move, and this page did not see it.
click('#image-move-cancel');
dialog().answer(true);
same('a cancel sends what the dialog was about', ['cancelmove', 'one'], [last().sub, last().data.shown]);
last().done({ status: 409 }, { error: 'The move has changed. Look at its state again.' });
same('a refused cancel asks what the move does now', quiet, said());
last().done(null, runs({ step: 'Checks', confirm: 'Keep the old files?<br>/a/b', shown: 'two' }));
same('...and draws it', ['Checks', false], [node('#image-move-step').content, node('#image-move-cancel').disabled]);
poll();
const old = last();
click('#image-move-cancel');
dialog().answer(true);
same('a cancel shows its message', ['post', 'cancelmove', { imageid: 7, shown: 'two' }, false], said());
same('no second click before the answer', true, node('#image-move-cancel').disabled);
last().done(null, status({ canceled: 'Files can stay in: /a/b.' }));
old.done(null, runs({ step: 'Old' }));
same('an answer from before the click draws nothing', ['', true], [node('#image-move-step').content, isHidden('#image-move-job')]);
same('the answer of the cancel is shown', ['Files can stay in: /a/b.', false], [node('#image-move-canceled').content, isHidden('#image-move-canceled')]);

choose('3:52');
click('#image-move-start');
last().done(null, runs({ step: 'Stopped', needsHelp: true, canRetry: true, isRunning: false }));
same('...also after the next answer', ['Files can stay in: /a/b.', false], [node('#image-move-canceled').content, isHidden('#image-move-canceled')]);
same('a stopped move is red, and there is no poll', [true, false, 0],
    [node('#image-move-job').classes['alert-danger'], node('#image-move-job').classes['alert-warning'], poll()]);
click('#image-move-retry');
same('a retry shows its message', ['post', 'retrymove', { imageid: 7, shown: 'one' }, false], said());
table.isReady = false;
last().done(null, runs({ placesKey: 'B', places: 'list B', options: 'pools B' }));
same('a list that DataTables still builds is not touched', undefined, node('#image-move-places').drawn);
table.isReady = true;
table.runs['init.dt.move']();
same('...then the new list and the new pools are drawn', ['list B', 'pools B', true, true, '3:52'],
    [node('#image-move-places').content, node('#image-move-target').content, table.isDestroyed, table.isStarted, node('#image-move-target').value]);
poll();
last().done(null, runs({ placesKey: 'B', places: 'list B', options: 'pools B' }));
same('...and only once', 1, node('#image-move-places').drawn);

poll();
last().done(null, status({ kept: 'The last move, 1:00, on storage node a: kept <b>' }));
same('FOG ended the move and kept the old files: the poll shows it, as text', ['The last move, 1:00, on storage node a: kept <b>', false],
    [node('#image-move-kept').content, isHidden('#image-move-kept')]);
choose('3:52');
click('#image-move-start');
last().done(null, runs());
same('...and the next move removes it', true, isHidden('#image-move-kept'));

isLoading = true;
same('no poll while another page loads', 0, poll());
isLoading = false;
poll();
isHere = false;
last().done(null, runs({ step: 'Late' }));
same('an answer after the page changed draws nothing', 'Copies', node('#image-move-step').content);
same('and the poll ends', [0, true], [poll(), polls[0].isEnded]);

load();
last().done(null, status());
choose('3:52:0');
click('#image-move-start');
same('an archive move submits the selected source and target',
    ['post', 'movecurrent', { imageid: 7, nodeid: '3', poolid: '52', movekind: 'archives', sourcepoolid: '0' }, false], said());
last().done(null, runs({ step: 'Archived generations: Waits', message: 'Waiting for the storage node' }));
same('the archive move shows the waiting reason and can be canceled',
    ['Archived generations: Waits', 'Waiting for the storage node', false],
    [node('#image-move-step').content, node('#image-move-message').content, node('#image-move-cancel').disabled]);

if (fails.length) {
    console.error('FAIL:\n  - ' + fails.join('\n  - '));
    process.exit(1);
}
console.log('ok  the move of the current image');
JS
