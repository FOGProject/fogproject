#!/bin/bash
#
# The Copy buttons of the Secure Boot page (#4229).
#
# This EXECUTES fog.secureboot.list.js on a jsdom page with the real jQuery and
# the markup of SecureBootPage::_copyField(). For each of the two buttons:
#
#  - HTTPS: the Clipboard API gets the value of its own field;
#  - HTTP: no Clipboard API, so execCommand('copy') runs on the selected field;
#  - each of the two fails, or throws: the page says that it did not copy;
#  - the message goes to the status line of the button, and to no other one;
#  - the page drawn a second time, as FOG's own navigation does: one click
#    copies once.
#
# Needs node and jsdom (tests/lib/find-jsdom.js). With one of them missing the
# test FAILS if CI is set, and prints SKIP otherwise.
#
# Usage: bash tests/secure-boot-page-js.test.sh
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

const jquery = fs.readFileSync(path.join(js, 'jquery.min.js'), 'utf8');
const script = fs.readFileSync(path.join(js, 'fog/secureboot/fog.secureboot.list.js'), 'utf8');
const values = {'secureboot-sha256': 'AA:11', 'secureboot-sha1': 'BB:22'};
const ids = Object.keys(values);
const markup = ids.map(id => '<input id="' + id + '" readonly value="' + values[id] + '">'
    + '<button type="button" class="secureboot-copy" data-field="' + id + '" data-copied="Copied."'
    + ' data-copy-failed="Could not copy."></button><div id="' + id + '-status" role="status"></div>').join('');

/** The page, with what the browser does for the two ways to copy. */
function open(secure, clipboard, exec) {
    const win = new jsdom.JSDOM('<!doctype html><body><main></main></body>', {
        runScripts: 'outside-only',
        url: (secure ? 'https' : 'http') + '://fog.example/fog/management/index.php?node=secureboot'
    }).window;
    const p = {win: win, api: [], exec: []};
    win.isSecureContext = secure;
    if (clipboard) {
        Object.defineProperty(win.navigator, 'clipboard', {value: {writeText: text => {
            p.api.push(text);
            return clipboard();
        }}});
    }
    win.document.execCommand = command => {
        const field = win.document.activeElement;
        p.exec.push([command, field.value.slice(field.selectionStart, field.selectionEnd)]);
        return exec();
    };
    win.eval(jquery);
    p.draw = () => {
        win.document.querySelector('main').innerHTML = markup;
        win.eval(script);
    };
    p.click = async id => {
        win.document.querySelector('[data-field="' + id + '"]').click();
        await new Promise(resolve => setTimeout(resolve, 0));
    };
    p.status = () => ids.map(id => win.document.getElementById(id + '-status').textContent);
    p.draw();
    return p;
}
const yes = () => true;
const no = () => false;
const boom = () => { throw new Error('refused'); };
const done = () => Promise.resolve();
const refuse = () => Promise.reject(new Error('refused'));

(async () => {
    for (const [i, id] of ids.entries()) {
        const only = text => ids.map((other, n) => n === i ? text : '');
        const value = values[id];

        let p = open(true, done, yes);
        await p.click(id);
        check(id + ', HTTPS: the Clipboard API gets the value', [p.api, p.exec], [[value], []]);
        check(id + ', HTTPS: its own line says Copied', p.status(), only('Copied.'));

        p = open(true, refuse, yes);
        await p.click(id);
        check(id + ', HTTPS, refused: the line says so', [p.api, p.status()], [[value], only('Could not copy.')]);

        p = open(false, null, yes);
        await p.click(id);
        check(id + ', HTTP: execCommand copies the selected value', p.exec, [['copy', value]]);
        check(id + ', HTTP: its own line says Copied', p.status(), only('Copied.'));

        for (const [how, exec] of [['false', no], ['an error', boom]]) {
            p = open(false, null, exec);
            await p.click(id);
            check(id + ', HTTP, ' + how + ': the line says so', [p.exec.length, p.status()], [1, only('Could not copy.')]);
        }

        // A Clipboard API that the browser shows but does not allow on HTTP.
        p = open(false, refuse, yes);
        await p.click(id);
        check(id + ', HTTP with a Clipboard API: it is not used', [p.api, p.status()], [[], only('Copied.')]);

        p = open(true, done, yes);
        p.draw();
        await p.click(id);
        check(id + ', a second visit: one click copies once', p.api, [value]);
    }
    if (failed) {
        process.exit(1);
    }
    console.log('ok  ' + passed + ' checks passed');
})();
NODEEOF
