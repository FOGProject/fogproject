#!/bin/sh
#
# The row "Storage pool" of the image create form, in the browser (#4098).
#
# This runs $.fn.initImagePoolUI of fog.common.js on a real DOM (jsdom) with
# the real jQuery. The answers of the server are made here, and
# tests/image-pool-choice-db.test.php checks the real ones. Checks that:
#  - the folder before the image path follows the select, as text;
#  - Automatic shows no folder, and each other choice after it shows its own;
#  - another storage group loads its own row, and a group with one pool has none;
#  - the last group wins when the answers come in another order;
#  - a failed load leaves no row and no folder, and says so;
#  - the reset of the create modal gives the row and the folder of its group.
#
# jsdom is found as in tests/lib/find-jsdom.js. With node or jsdom missing that
# part FAILS if CI is set, and prints SKIP otherwise.
#
# Usage: sh tests/image-pool-choice.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
JS="$ROOT/packages/web/management/js/fog"

for page in "add:#image-create-form" "list:#create-form"; do
    file="$JS/image/fog.image.${page%%:*}.js"
    if ! grep -qF "\$('${page#*:}').initImagePoolUI();" "$file"; then
        echo "FAIL: $file does not start the storage pool row"
        exit 1
    fi
done

if ! command -v node >/dev/null 2>&1; then
    if [ -n "${CI:-}" ]; then
        echo "FAIL: node is not installed"
        exit 1
    fi
    echo "SKIP: node is not installed"
    exit 0
fi

node - "$ROOT" <<'NODEEOF'
'use strict';
const fs = require('fs');
const repo = process.argv[2];
const jsdom = require(repo + '/tests/lib/find-jsdom.js')(repo);
if (!jsdom) {
    console.log((process.env.CI ? 'FAIL' : 'SKIP') + ': jsdom is not installed');
    process.exit(process.env.CI ? 1 : 0);
}
const read = name => fs.readFileSync(repo + '/packages/web/management/js/' + name, 'utf8');
let failed = 0;
function check(name, ok) {
    console.log((ok ? 'PASS: ' : 'FAIL: ') + name);
    failed += ok ? 0 : 1;
}

const row = extra => '<div class="row mb-3" id="pool-row"><label for="storagePoolID">Storage pool</label>'
    + '<select name="storagePoolID" id="storagePoolID">'
    + '<option value="" data-path="/images">Default pool (/images)</option>'
    + '<option value="auto">Automatic (most free space)</option>'
    + '<option value="12" data-path="' + extra + '">extra</option></select></div>';
const form = (pools, folder) => '<form id="create-form">'
    + '<div class="row mb-3"><div class="input-group">'
    + (folder ? '<span class="input-group-text">' + folder + '/</span>' : '')
    + '<input name="path" id="path"></div></div>'
    + '<div class="row mb-3"><select name="storagegroup" id="storagegroup">'
    + '<option value="1" selected>Main</option><option value="2">Second</option><option value="3">Third</option>'
    + '</select></div>' + pools + '<div class="row mb-3" id="after"></div></form><button id="send"></button>';

function page(body) {
    const w = new jsdom.JSDOM('<!doctype html><body></body>', {
        runScripts: 'outside-only',
        pretendToBeVisual: true,
        virtualConsole: new jsdom.VirtualConsole(),
        url: 'http://localhost/fog/management/index.php'
    }).window;
    w.eval(read('jquery.min.js'));
    w.Pace = {track: fn => fn()};
    w.eval(read('fog/fog.common.js'));
    w.document.body.innerHTML = body;
    const $ = w.jQuery;
    const p = {asked: [], said: []};
    $.ajax = options => {
        const answer = $.Deferred();
        p.asked.push({group: options.data.storagegroup, url: options.url, answer: answer});
        return answer.promise();
    };
    $.notifyFromAPI = body => p.said.push(body);
    $('#create-form').initImagePoolUI();
    const el = id => w.document.getElementById(id);
    p.w = w;
    p.el = el;
    p.set = (id, value) => {
        el(id).value = value;
        el(id).dispatchEvent(new w.Event('change', {bubbles: true}));
    };
    p.prefix = () => {
        const all = w.document.querySelectorAll('.input-group-text');
        return all.length === 1 ? all[0].textContent : all.length;
    };
    p.settle = () => new Promise(done => w.setTimeout(done, 20));
    return p;
}

(async function () {
    // ----- one group, with a choice
    let p = page(form(row('/data/&lt;b&gt;x&lt;/b&gt;/'), '/images'));
    p.set('storagePoolID', '12');
    check('the folder follows the select, as text, with one slash: ' + p.prefix(),
        p.prefix() === '/data/<b>x</b>/' && !p.w.document.querySelector('.input-group b'));
    p.set('storagePoolID', '');
    check('the default gives its folder back', p.prefix() === '/images/');
    check('the select asks the server nothing', p.asked.length === 0);

    // ----- another group
    p.set('storagePoolID', '12');
    p.set('storagegroup', '2');
    check('a change of the group asks for its pools', p.asked.length === 1 && p.asked[0].group === '2'
        && /node=image&sub=addPoolChoices$/.test(p.asked[0].url));
    check('the pools of the old group are gone at once', p.el('storagePoolID') === null);
    check('no create before the answer', p.el('send').disabled);
    p.asked[0].answer.resolve({row: '', path: '/one'});
    check('a group with one pool has its folder and no row', p.prefix() === '/one/' && p.el('pool-row') === null);
    check('...and a create can start', !p.el('send').disabled);
    p.set('storagegroup', '1');
    p.asked[1].answer.resolve({row: row('/data/images'), path: '/images'});
    check('the row is back below the storage group',
        p.el('storagegroup').closest('.row').nextElementSibling === p.el('pool-row')
        && p.el('pool-row').nextElementSibling === p.el('after'));
    p.set('storagePoolID', '12');
    check('the folder follows the new select', p.prefix() === '/data/images/');

    // ----- answers in another order
    p.set('storagegroup', '2');
    p.set('storagegroup', '3');
    p.asked[2].answer.resolve({row: row('/wrong'), path: '/wrong'});
    check('an early answer for another group is not used', p.prefix() === '/data/images/' && p.el('pool-row') === null
        && p.el('send').disabled);
    p.asked[3].answer.resolve({row: '', path: '/third'});
    check('the last group wins', p.prefix() === '/third/' && p.el('pool-row') === null && !p.el('send').disabled);
    p.set('storagegroup', '2');
    p.set('storagegroup', '3');
    p.asked[5].answer.resolve({row: '', path: '/third'});
    p.asked[4].answer.resolve({row: row('/wrong'), path: '/wrong'});
    check('...also when its answer is the first one', p.prefix() === '/third/' && p.el('pool-row') === null);

    // ----- a failure
    p.set('storagegroup', '2');
    p.asked[6].answer.reject({status: 500, responseJSON: {error: 'no'}});
    check('a failed load says so, and shows no folder', p.said.length === 1 && p.said[0].error === 'no' && p.prefix() === 0
        && !p.el('send').disabled);
    const line = 'The storage pools could not be read. The image goes to the default pool.';
    const lines = () => Array.from(p.w.document.querySelectorAll('.form-text')).map(e => e.textContent);
    check('...and the field says where the image goes: ' + lines(), lines().join() === line
        && p.el('storagegroup').closest('.row').querySelector('.form-text') !== null);
    p.set('storagegroup', '3');
    p.asked[7].answer.reject({status: 500, responseJSON: {error: 'no'}});
    check('a second failure gives one line: ' + lines(), lines().join() === line);
    p.set('storagegroup', '1');
    p.asked[8].answer.resolve({row: row('/data/images'), path: '/images'});
    check('the next load shows the folder again', p.prefix() === '/images/' && p.el('pool-row') !== null);
    check('...and the line is gone', lines().length === 0);

    // ----- the reset of the modal
    p = page(form(row('/data/images'), '/images'));
    p.set('storagePoolID', '12');
    p.el('create-form').reset();
    await p.settle();
    check('a reset gives the default pool and its folder',
        p.asked.length === 0 && p.el('storagePoolID').value === '' && p.prefix() === '/images/');
    p.set('storagegroup', '2');
    p.asked[0].answer.resolve({row: '', path: '/one'});
    p.el('create-form').reset();
    await p.settle();
    check('a reset to another group asks for its pools', p.asked.length === 2 && p.asked[1].group === '1');
    p.asked[1].answer.resolve({row: row('/data/images'), path: '/images'});
    check('...and shows them', p.prefix() === '/images/' && p.el('pool-row') !== null);

    // ----- Automatic
    p = page(form(row('/data/images'), '/images'));
    p.set('storagePoolID', 'auto');
    check('Automatic shows no folder: ' + p.prefix(), p.prefix() === 0 && p.asked.length === 0);
    p.set('storagePoolID', '');
    check('...and the default pool after it shows its own', p.prefix() === '/images/');
    p.set('storagePoolID', 'auto');
    p.set('storagePoolID', '12');
    check('...and so does a named pool', p.prefix() === '/data/images/');
    p.set('storagePoolID', 'auto');
    p.el('create-form').reset();
    await p.settle();
    check('a reset after Automatic gives the default pool and its folder',
        p.asked.length === 0 && p.el('storagePoolID').value === '' && p.prefix() === '/images/');
    p.set('storagePoolID', 'auto');
    p.set('storagegroup', '2');
    p.asked[0].answer.resolve({row: '', path: '/one'});
    check('another group after Automatic shows its own folder', p.prefix() === '/one/' && p.el('pool-row') === null);
    p.set('storagegroup', '1');
    p.asked[1].answer.resolve({row: row('/data/images'), path: '/images'});
    check('...and a group with a choice starts with its default pool', p.el('storagePoolID').value === '' && p.prefix() === '/images/');

    // ----- one path
    p = page(form('', '/images'));
    p.el('create-form').reset();
    await p.settle();
    check('a form with one path stays as it is', p.asked.length === 0 && p.prefix() === '/images/');

    process.exit(failed ? 1 : 0);
})().catch(e => {
    console.log('FAIL: ' + (e && e.stack || e));
    process.exit(1);
});
NODEEOF
