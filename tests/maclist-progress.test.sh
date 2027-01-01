#!/bin/bash
#
# The two dialogs of the MAC Address List page show that a request runs, stay
# open until its answer is there, and say what happened (#4231). After Confirm
# nothing moved, and a failure closed the dialog without a word.
#
# Runs the real page script in jsdom with the real jQuery, Bootstrap and
# fog.common.js (tests/lib/fog-page.js), on the HTML of the real maclist().
#
# Usage: bash tests/maclist-progress.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
if ! command -v node >/dev/null 2>&1; then
    [ -n "${CI:-}" ] && { echo "FAIL: node is not installed"; exit 1; }
    echo "SKIP: node is not installed"
    exit 0
fi

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT

export FOG_TEST_ROOT="$ROOT"
export FOG_TEST_HTML="$WORK/maclist.html"
php <<'PHPEOF' || { echo "FAIL: maclist() did not render"; exit 1; }
<?php
require_once getenv('FOG_TEST_ROOT') . '/tests/lib/fog-test-harness.php';
FogTestHarness::boot('maclist-progress');
FogTestHarness::fakeDb();
$user = (new \FOG\Items\User())->set('id', 3)->set('name', 'admin');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic('Authorization', '_permCache', [3 => ['settings.edit']]);
$GLOBALS['node'] = 'about';
$GLOBALS['sub'] = 'maclist';
ob_start();
(new \ReflectionClass('FOG\Pages\FOGConfigurationPage'))
    ->newInstanceWithoutConstructor()
    ->maclist();
file_put_contents(getenv('FOG_TEST_HTML'), ob_get_clean());
FogTestHarness::verdict(0);
PHPEOF

node - <<'NODEEOF'
const fs = require('fs');
const root = process.env.FOG_TEST_ROOT;
const page = require(root + '/tests/lib/fog-page.js');
const js = root + '/packages/web/management/js/';
const html = fs.readFileSync(process.env.FOG_TEST_HTML, 'utf8');
const NO_ANSWER = 'The server gave no answer. Reload this page to see the count.';
const RUNS = {
    updatemacs: 'FOG downloads the list and imports it. This can take a minute or two. Keep this page open.',
    deletemacs: 'FOG deletes the list.'
};

const sleep = ms => new Promise(done => setTimeout(done, ms));
// Waits for a state that Bootstrap reaches after its fade.
async function until(name, test) {
    for (let i = 0; i < 200; i++) {
        if (test()) {
            return;
        }
        await sleep(10);
    }
    page.check(name, true, false);
}

async function open(id) {
    const win = page.open(html, {address: '?node=about&sub=maclist'});
    if (win.document.readyState === 'loading') {
        await new Promise(done => win.document.addEventListener('DOMContentLoaded', done));
    }
    const $ = win.jQuery;
    const p = {win, $, id, posts: [], toasts: [], answered: 0};
    win.eval(fs.readFileSync(js + 'bootstrap5.bundle.min.js', 'utf8'));
    win.Pace.ignore = run => run();
    win.Common = {node: 'about', sub: 'maclist'};
    const notifyFromAPI = $.notifyFromAPI;
    $.notifyFromAPI = function() {
        p.answered++;
        return notifyFromAPI.apply(this, arguments);
    };
    $.notify = (title, body, type) => p.toasts.push([title, body, type]);
    // The real $.ajax, with no network: a post waits for p.answer().
    $.ajaxTransport('+*', options => ({
        send: (headers, complete) => {
            p.posts.push(options.data);
            p.answer = (status, body) => complete(status, status ? 'x' : 'error', {
                text: typeof body === 'string' ? body : JSON.stringify(body)
            });
        },
        abort: () => {}
    }));
    win.eval(fs.readFileSync(js + 'fog/about/fog.about.maclist.js', 'utf8'));

    p.modal = $('#' + id + 'modal')[0];
    p.shown = 0;
    p.hidden = 0;
    p.modal.addEventListener('shown.bs.modal', () => p.shown++);
    p.modal.addEventListener('hidden.bs.modal', () => p.hidden++);
    p.off = () => ['Confirm', 'Cancel'].map(name => $('#' + id + name).prop('disabled'));
    // Shown: no part of the dialog around it is hidden.
    p.visible = el => $(el).closest('.d-none').length === 0;
    p.runs = () => {
        const status = $(p.modal).find('[role="status"]');
        const spinner = status.find('.spinner-border');
        return spinner.length === 1 && p.visible(spinner) ? status.text().trim() : '';
    };
    p.reason = () => $(p.modal).find('.text-danger').filter((i, el) => p.visible(el)).text();
    p.show = async () => {
        const before = p.shown;
        $('#' + id).trigger('click');
        await until(id + ': the dialog opens', () => p.shown > before);
    };
    p.confirm = () => $('#' + id + 'Confirm').trigger('click');
    p.ways = {
        Esc: () => p.modal.dispatchEvent(new win.KeyboardEvent('keydown', {key: 'Escape', bubbles: true})),
        'a click beside it': () => ['mousedown', 'click'].forEach(name =>
            p.modal.dispatchEvent(new win.MouseEvent(name, {bubbles: true}))),
        Cancel: () => $('#' + id + 'Cancel')[0].click()
    };
    return p;
}

async function closes(p, when) {
    for (const way of Object.keys(p.ways)) {
        const before = p.hidden;
        p.ways[way]();
        await until(p.id + ': ' + way + ' closes the dialog ' + when, () => p.hidden > before);
        page.check(p.id + ': after ' + way + ' the page buttons are on', [false, false],
            [p.$('#updatemacs').prop('disabled'), p.$('#deletemacs').prop('disabled')]);
        await p.show();
    }
}

async function dialog(id, post, success, failure) {
    const p = await open(id);
    const $ = p.$;
    const count = () => $('#lookupcount').text();
    const before = count();

    await p.show();
    page.check(id + ': no spinner before Confirm', '', p.runs());
    page.check(id + ': the buttons are on before Confirm', [false, false], p.off());
    await closes(p, 'before the request');

    p.confirm();
    page.check(id + ': the post', [post], p.posts);
    page.check(id + ': the spinner and its text', RUNS[id], p.runs());
    page.check(id + ': both buttons are off', [true, true], p.off());
    const hidden = p.hidden;
    for (const way of Object.keys(p.ways)) {
        p.ways[way]();
        // Past an emulated end of a fade, which Bootstrap gives 5 ms.
        await sleep(50);
        page.check(id + ': ' + way + ' does not close it during the request',
            [hidden, true], [p.hidden, p.modal.classList.contains('show')]);
    }
    // The button is off, so this reaches only a handler that does not care.
    $(p.modal).modal('hide');
    await sleep(50);
    page.check(id + ': nothing closes it during the request',
        [hidden, true], [p.hidden, p.modal.classList.contains('show')]);
    $('#' + id + 'Confirm')[0].click();
    page.check(id + ': one post', 1, p.posts.length);

    // A 500 with a reason.
    p.answer(500, failure);
    page.check(id + ', a failure: the reason is in the dialog', failure.error, p.reason());
    page.check(id + ', a failure: the message, one time',
        [1, [[failure.title, failure.error, 'error']]], [p.answered, p.toasts]);
    page.check(id + ', a failure: no spinner', '', p.runs());
    page.check(id + ', a failure: the buttons are on', [false, false], p.off());
    page.check(id + ', a failure: the count', String(failure.count), count());
    page.check(id + ', a failure: Confirm has the focus', id + 'Confirm',
        p.win.document.activeElement.id);
    await sleep(50);
    page.check(id + ', a failure: the dialog stays open',
        [hidden, true], [p.hidden, p.modal.classList.contains('show')]);
    await closes(p, 'after the request');
    page.check(id + ': the old reason is gone when it opens again', '', p.reason());

    // No answer, and an answer that is not JSON. Each is a second try in the
    // same dialog.
    for (const [name, status, body] of [
        ['status 0', 0, ''],
        ['a 504 page of a proxy', 504, '<html>504 Gateway Time-out</html>'],
        ['a 200 that is not JSON', 200, '<html>Sign in</html>']
    ]) {
        p.toasts.length = 0;
        p.answered = 0;
        p.confirm();
        page.check(id + ', ' + name + ': the old reason is gone', '', p.reason());
        page.check(id + ', ' + name + ': the spinner is back', RUNS[id], p.runs());
        p.answer(status, body);
        page.check(id + ', ' + name + ': the reason', NO_ANSWER, p.reason());
        page.check(id + ', ' + name + ': the message, one time',
            [1, [['No answer from the server', NO_ANSWER, 'error']]], [p.answered, p.toasts]);
        page.check(id + ', ' + name + ': the buttons are on', [false, false], p.off());
    }

    // An internal error: the dialog itself has the reference (#4556).
    p.confirm();
    p.answer(500, {title: 'x', error: 'Failed.', code: 'server.internal', instance: 'urn:fog:request:0a1b0a1b0a1b0a1b0a1b0a1b0a1b0a1b'});
    page.check(id + ', an internal error: the reason has the reference', 'Failed.\nReference: 0a1b0a1b0a1b0a1b0a1b0a1b0a1b0a1b', p.reason());

    // The next try works.
    p.toasts.length = 0;
    p.answered = 0;
    p.confirm();
    page.check(id + ', success: the count changes only now', String(failure.count), count());
    p.answer(200, success);
    await until(id + ', success: the dialog closes', () => p.hidden > hidden + 3);
    page.check(id + ', success: the count', String(success.count), count());
    page.check(id + ', success: the green message, one time',
        [1, [[success.title, success.msg, 'success']]], [p.answered, p.toasts]);
    page.check(id + ', success: the page buttons are on', [false, false],
        [$('#updatemacs').prop('disabled'), $('#deletemacs').prop('disabled')]);
    await p.show();
    page.check(id + ', after a success: a clean dialog', ['', '', [false, false]],
        [p.runs(), p.reason(), p.off()]);
    page.check(id + ': the count was there from the start', true, before !== '');
}

(async () => {
    await dialog('updatemacs', 'update=1',
        {title: 'MAC vendor list updated', msg: 'FOG imported 38,412 makers.', count: 38412},
        {title: 'MAC vendor list not updated', error: 'The site <b>did not</b> answer.', count: 7});
    await dialog('deletemacs', 'clear=1',
        {title: 'MAC vendor list deleted', msg: 'The MAC vendor list is empty now.', count: 0},
        {title: 'MAC vendor list not deleted', error: 'The database could not delete the list.', count: 7});

    // An answer inside the fade of the opening dialog: Bootstrap drops a
    // hide() there, and the dialog stayed for good.
    const p = await open('updatemacs');
    p.$('#updatemacs').trigger('click');
    p.confirm();
    p.answer(200, {title: 'x', msg: 'x', count: 1});
    await until('a fast answer closes the dialog', () => p.hidden === 1);
    page.finish();
})().catch(e => {
    console.log('FAIL: ' + e.stack);
    process.exit(1);
});
NODEEOF
