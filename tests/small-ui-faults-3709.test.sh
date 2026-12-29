#!/bin/bash
# The host list, Audit Log and modal faults of #3709, run against the shipped
# JavaScript.
#
# 1. bootstrap-jquery-shim.js re-triggered each modal event that Bootstrap had
#    already fired through jQuery. Each .on('*.bs.modal') handler ran twice, so
#    "Edit groups" destroyed its select2 a second time and threw.
# 2. The Edit groups search used the deprecated path names/name=<term>.
# 3. The Audit Log dialog printed the stored time format, not the viewer's.
set -eu
cd "$(dirname "$0")/.."

if ! command -v node >/dev/null 2>&1; then
    echo 'SKIP: node is not installed'
    exit 0
fi

node - packages/web/management/js <<'NODEEOF'
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const js = process.argv[2];
const read = file => fs.readFileSync(js + '/' + file, 'utf8');

// 1. The shim must add no listener for a modal event. Bootstrap delivers each
// one to jQuery, so a listener here is a second delivery.
const listened = [];
const element = {addEventListener: name => listened.push(name)};
let shown = 0;
const $ = {fn: {}, Event: () => ({isDefaultPrevented: () => false})};
const collection = {each(callback) { callback.call(element); return this; }};
vm.runInNewContext(read('fog/bootstrap-jquery-shim.js'), {
  jQuery: $,
  window: {bootstrap: {Modal: {prototype: {}, getOrCreateInstance: () => ({show() { shown++; }, hide() {}})}}, addEventListener() {}}
});
$.fn.modal.call(collection, {show: false});
$.fn.modal.call(collection, 'show');
assert.equal(shown, 1, 'the shim still opens a modal');
assert.deepEqual(listened, [], 'the shim must not re-trigger modal events');
// The premise: Bootstrap fires through jQuery unless the page opts out.
assert.ok(read('bootstrap5.bundle.min.js').includes('data-bs-no-jquery'),
  'the vendored Bootstrap delivers its events through jQuery');

// 2. The URL of the Edit groups search, from the shipped function.
const list = read('fog/host/fog.host.list.js');
const found = list.match(/url: (function\(params\) \{[\s\S]*?\n {16}\}),/);
assert.ok(found, 'the search URL function is found');
const url = vm.runInNewContext('(' + found[1] + ')');
['Lab', 'Lab Room 2', 'a/b', '50%', '2024 %20', 'x;y', 'R&D', 'a=b'].forEach(term => {
  const built = url({term});
  assert.ok(built.startsWith('../group/names?filter='), 'canonical path: ' + built);
  // Decode as the server does: PHP decodes the query string once, then
  // handleWhereItems() parses the filter as a query string.
  const filter = new URL(built, 'https://fog.test/fog/management/').searchParams.get('filter');
  const parsed = new URLSearchParams(filter);
  assert.deepEqual([...parsed.keys()], ['name'], 'one filter key for ' + term);
  assert.equal(parsed.get('name'), '*' + term + '*', 'the term arrives whole');
});

// 3. The dialog's "When", from the shipped showDetail().
const audit = read('fog/audit/fog.audit.list.js');
const start = audit.indexOf('function showDetail(row) {');
const end = audit.indexOf("+ pair('Who'", start);
assert.ok(start !== -1 && end !== -1, 'showDetail() is found');
const when = row => vm.runInNewContext(
  audit.slice(start, end) + '; return html; } showDetail(row)',
  {row, pair: (term, value) => value, FOG_DISPLAY_SUFFIX: '__display',
    $: {escapeHtml: value => value}}
);
assert.equal(when({createdTime: '2026-12-24 17:13:11', createdTime__display: '12/24/2026 5:13:11 PM'}),
  '12/24/2026 5:13:11 PM', 'the dialog shows the format of the list');
assert.equal(when({createdTime: '2026-12-24 17:13:11'}), '2026-12-24 17:13:11',
  'without a display value the dialog shows the stored one');

console.log('PASS: small UI faults (#3709)');
NODEEOF
