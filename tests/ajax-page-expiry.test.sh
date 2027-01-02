#!/usr/bin/env bash
# Exercise the AJAX navigation handler with and without a management fragment.
set -eu
cd "$(dirname "$0")/.."

if ! command -v node >/dev/null 2>&1; then
    echo 'SKIP: node is not installed'
    exit 0
fi

node - "${1:-packages/web/management/js/fog/fog.common.js}" <<'JS'
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const source = fs.readFileSync(process.argv[2], 'utf8');
const start = source.indexOf('  function doPageLoad(');
const end = source.indexOf('  function renderPage(', start);
assert.ok(start !== -1 && end > start, 'The AJAX navigation handler must be present');
const handler = source.slice(start, end);

function openPage(headers, addressMoved = false) {
    const target = 'index.php?node=host&sub=list';
    const visits = [];
    const contents = [];
    const history = [];
    const loading = [];
    const scrollLocks = new Set();
    const effects = {
        setLoading: value => loading.push(value),
        addClass: value => scrollLocks.add(value),
        removeClass: value => scrollLocks.delete(value),
        animate() {},
        each() {},
        attr() {},
        empty() { return effects; },
        html: data => contents.push(data)
    };
    const $ = () => effects;
    $.xhrPool = { abortAll() {} };
    $.ajaxSettings = { xhr: () => ({}) };
    $.ajax = (url, options) => {
        assert.equal(url, target);
        assert.equal(options.headers['X-Requested-With'], 'AjaxPageLink');
        assert.equal(options.data.contentOnly, true);
        return {
            done: callback => {
                callback('response body', 'success', {
                    getResponseHeader: name => headers[name] ?? null
                });
                return { fail() {} };
            }
        };
    };
    const sandbox = {
        $,
        document: { title: '' },
        addressMoved,
        pageNumber: 0,
        window: { location: { assign: url => visits.push(url), reload: () => visits.push('reload') } },
        history: { pushState: (state, title, url) => history.push(url) },
        redirectedPage() { return null; },
        pageAddress() { return ''; },
        showInMenu() {},
        clearAllIntervals() {},
        reinitialize() {},
        renderPage() {
            assert.ok(headers['X-FOG-Stylesheets'], 'Only a valid fragment can be rendered');
        }
    };
    vm.runInNewContext('var ajaxPageLoading = false;\n' + handler, sandbox);
    const branch = { addClass() { return branch; }, children() { return branch; }, removeAttr() {} };
    sandbox.doPageLoad(target, { addClass() {}, parents() { return branch; } });
    return { target, visits, contents, history, loading, scrollLocks };
}

const expired = openPage({});
assert.deepEqual(expired.visits, [expired.target]);
assert.deepEqual(expired.contents, []);
assert.deepEqual(expired.history, []);

// After Back the address already names the page and its tab: a reload keeps both.
assert.deepEqual(openPage({}, true).visits, ['reload']);

const valid = openPage({ 'X-FOG-Stylesheets': '[]', 'X-FOG-PageTitle': 'Hosts' });
assert.deepEqual(valid.visits, []);
assert.deepEqual(valid.contents, ['response body']);
assert.deepEqual(valid.history, [valid.target]);
assert.deepEqual(valid.loading, [true, false]);
assert.equal(valid.scrollLocks.size, 0);
console.log('PASS AJAX navigation renders valid fragments and opens the full page after session loss');
JS
