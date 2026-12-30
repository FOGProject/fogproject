#!/bin/bash
# The introduction on the API Documentation page: the real Swagger UI bundle
# and the real page script, in jsdom, with the version 1 document.
#
#  - The title is on the page. All the rest of the introduction is in one
#    section, which is closed.
#  - The section holds each sentence of the description, the tokens and the
#    addresses of the full documents. The one of version 2 is no link.
#  - "RFC 9457" is in a sentence. A real numbered list stays a list.
#  - The section stays as it is when the version changes, and is closed at the
#    next visit, which uses the console again.
#
# FOG_JSDOM_PATH names a jsdom install (tests/lib/find-jsdom.js).
# Exit status 0 = pass or skip, 1 = fail.

set -eu
command -v node >/dev/null 2>&1 || { echo 'SKIP: node is not installed'; exit 0; }
root=$(cd "$(dirname "$0")/.." && pwd)

work=$(mktemp -d) || exit 1
trap 'rm -rf "$work"' EXIT
# The document as the page gets it. The frozen fixture has no descriptions.
php -r '
    require $argv[1] . "/tests/lib/fog-test-harness.php";
    FogTestHarness::boot("apidocs-introduction");
    FogTestHarness::fakeDb();
    \FOG\Base\FOGBase::$httpproto = "https";
    \FOG\Base\FOGBase::$httphost = "fog.example.invalid";
    file_put_contents($argv[2], json_encode(\FOG\Router\OpenAPI::document(true, true)));
    FogTestHarness::verdict();
' "$root" "$work/v1.json" >/dev/null

node - "$root" "$work/v1.json" <<'NODE'
'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const root = process.argv[2];
const jsdom = require(root + '/tests/lib/find-jsdom.js')(root);
if (!jsdom) {
    console.log('SKIP: jsdom is not installed');
    process.exit(0);
}
const read = file => fs.readFileSync(root + '/packages/web/management/js/' + file, 'utf8');

const v1 = JSON.parse(fs.readFileSync(process.argv[3], 'utf8'));
const description = v1.info.description;
assert.ok(/\n9457\) that also keeps/.test(description), 'the frozen text has the line that this test is about');
// Real lists, and numbers that must stay where they are.
const lists = {
    openapi: '3.0.3',
    paths: {},
    info: {
        title: 'Lists', version: '9.9.9', license: {name: 'GPL-3.0'},
        description: [
            'First this:', '1. alpha', '2. beta', '', '   more', '3. gamma', '',
            '- bullet', '7) seven', '', 'para (step', '14. of it) ends', '',
            '```', 'code', '5) five', '```', '',
            '# Head', '4. four', '', 'After a blank line', '', '8) eight'
        ].join('\n')
    }
};

const pages = {'/v1': v1, '/lists': lists};
const definitions = [{name: 'One', url: '/v1'}, {name: 'Two', url: '/lists'}];
const texts = {
    label: 'API version', about: 'About this API', tokens: 'Tokens are on the **API** tab.',
    documents: 'The full documents:', v1: 'Version 1', v2: 'Version 2', needsToken: 'It needs an API token.',
    copy: 'Copy', copied: 'Copied.', copyFailed: 'Not copied.'
};
const dom = new jsdom.JSDOM('<!doctype html><body><div id="page"></div></body>', {
    url: 'https://fog.example.invalid/fog/management/index.php?node=apidocs',
    runScripts: 'outside-only',
    pretendToBeVisual: true
});
const {window} = dom;
const {document} = window;
const fetched = [];
window.fetch = request => {
    const url = new URL(typeof request === 'string' ? request : request.url, window.location.href);
    fetched.push(url.pathname);
    const body = JSON.stringify(pages[url.pathname]);
    return Promise.resolve({
        ok: true, status: 200, statusText: 'OK', url: String(url),
        headers: new Map([['content-type', 'application/json']]),
        text: () => Promise.resolve(body)
    });
};
let copied = '';
document.execCommand = () => { copied = String(window.getSelection()); return true; };

/** A visit: the server's container, then the page script runs again. */
function visit() {
    const page = document.getElementById('page');
    page.textContent = '';
    const container = document.createElement('div');
    container.id = 'apidocs-container';
    container.setAttribute('data-definitions', JSON.stringify(definitions));
    container.setAttribute('data-texts', JSON.stringify(texts));
    container.setAttribute('data-v1-url', 'https://fog.example.invalid/fog/api/v1/system/openapi');
    container.setAttribute('data-v2-url', 'https://fog.example.invalid/fog/api/v2/openapi');
    page.appendChild(container);
    window.eval(read('fog/apidocs/fog.apidocs.list.js'));
}
const $ = selector => document.querySelector('#apidocs-container ' + selector);
const plain = text => text.replace(/\s+/g, ' ').trim();
async function until(what, test) {
    for (let i = 0; i < 600; i++) {
        if (test()) { return; }
        await new Promise(resolve => setTimeout(resolve, 50));
    }
    assert.fail('waited 30 seconds for ' + what);
}
const title = () => plain(($('.info .title') || {textContent: ''}).textContent);
async function choose(url, name) {
    const select = $('.topbar select');
    Object.getOwnPropertyDescriptor(window.HTMLSelectElement.prototype, 'value').set.call(select, url);
    select.dispatchEvent(new window.Event('change', {bubbles: true}));
    await until(name, () => title().startsWith(name));
}

(async () => {
    ['swagger-ui-bundle.js', 'swagger-ui-standalone-preset.js', 'fog/apidocs/fog.apidocs.snippets.js']
        .forEach(file => window.eval(read(file)));
    visit();
    await until('the document', () => title() !== '');

    assert.equal(plain($('.topbar .select-label span').textContent), 'API version');
    const about = $('details');
    assert.ok(about, 'the introduction is in a section');
    assert.equal(document.querySelectorAll('#apidocs-container details.fog-apidocs-about').length, 1);
    assert.equal(about.open, false, 'the section is closed at the start');
    assert.equal(plain($('details > summary').textContent), 'About this API');
    const heading = $('.fog-apidocs-info > .info .title');
    assert.ok(!about.contains(heading) && plain(heading.textContent).includes(v1.info.title), 'the title is above it');
    assert.ok(plain(heading.textContent).includes(v1.info.version), 'and so is the version');

    // Everything of the introduction, and in order.
    const inside = plain(about.textContent);
    // Markdown as text: the marks go, and so does the difference in spaces.
    const sentences = plain(description.replace(/`/g, '')).split(/(?<=[.:]) (?=[A-Z])/);
    assert.ok(sentences.length > 40);
    for (const sentence of sentences) {
        assert.ok(inside.includes(sentence), 'the section holds: ' + sentence);
        assert.ok(!plain($('.fog-apidocs-info > .info').textContent).includes(sentence));
    }
    const order = [sentences[0], 'GPL-3.0', 'Tokens are on the API tab.', 'The full documents:', 'Version 1 https://fog.example.invalid/fog/api/v1/system/openapi', 'Version 2 https://fog.example.invalid/fog/api/v2/openapi', 'It needs an API token.'];
    const places = order.map(text => inside.indexOf(text));
    assert.ok(places.every((place, i) => place >= 0 && (i === 0 || place > places[i - 1])), 'the parts are in order: ' + places);

    // The line that starts with 9457.
    assert.ok(inside.includes('problem document (RFC 9457) that also keeps the legacy error key.'));
    assert.equal(about.querySelectorAll('ol').length, 0, 'the description has no numbered list');

    // The addresses.
    const links = Array.from(about.querySelectorAll('.fog-apidocs-documents a')).map(a => a.href);
    assert.deepEqual(links, ['https://fog.example.invalid/fog/api/v1/system/openapi'], 'version 2 is no link');
    about.querySelector('.fog-apidocs-documents button').click();
    await until('the copy', () => about.textContent.includes('Copied.'));
    assert.equal(copied, 'https://fog.example.invalid/fog/api/v2/openapi');

    // The section stays open for another version, and real lists are lists.
    $('details > summary').click();
    await until('the open section', () => $('details').open);
    await new Promise(resolve => setTimeout(resolve, 50));
    await choose('/lists', 'Lists');
    assert.equal($('details').open, true, 'the section stays open');
    const items = Array.from($('details').querySelectorAll('.description ol'))
        .map(ol => [ol.getAttribute('start') || '1', ol.children.length]);
    assert.deepEqual(items, [['1', 3], ['7', 1], ['4', 1], ['8', 1]]);
    const text = $('details .description').textContent;
    assert.ok(text.includes('para (step 14. of it) ends'));
    assert.ok(text.includes('code\n5) five'), 'a code block keeps its lines');

    // The next visit: the same console, no new document, and closed again.
    const mount = window.fogApidocsConsole;
    const before = fetched.length;
    visit();
    assert.equal(document.getElementById('apidocs-container').firstChild, mount);
    assert.equal($('details').open, false, 'the section is closed at a new visit');
    await new Promise(resolve => setTimeout(resolve, 50));
    assert.equal(fetched.length, before);
    await choose('/v1', v1.info.title);
    assert.equal($('details').open, false, 'and stays closed');

    console.log('PASS: the introduction is in one closed section, and its text is whole');
    process.exit(0);
})().catch(error => {
    console.error(error);
    process.exit(1);
});
NODE
