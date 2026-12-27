#!/bin/sh
# A saved filter goes back to the first page. SearchBuilder's rebuild() draws
# the page the table is on, which can be past the last row of the result.
if ! command -v node >/dev/null 2>&1; then
    echo "SKIP saved filter first page: node is not installed"
    exit 0
fi
cd "$(dirname "$0")/.." || exit 1
node - <<'JS'
const assert = require('node:assert/strict');
const text = require('node:fs').readFileSync('packages/web/management/js/fog/fog.filters.js', 'utf8');
const from = text.indexOf('    function applyFilter(');
assert.notEqual(from, -1);
const code = text.slice(from, text.indexOf('\n    }\n', from) + 7);
const run = value => {
    const calls = [];
    const dt = { page: n => calls.push(['page', n]), searchBuilder: { rebuild: d => calls.push(['rebuild', d]) } };
    new Function('$', 'showChip', code + 'return applyFilter;')(
        { notify: () => calls.push(['notify']) }, () => calls.push(['chip'])
    )(dt, { name: 'Dell', value });
    return calls;
};
assert.deepEqual(run('{"logic":"AND"}'), [['page', 0], ['rebuild', { logic: 'AND' }], ['chip']]);
// A filter that cannot be read leaves the table where it is.
assert.deepEqual(run('{'), [['notify']]);
console.log('PASS: a saved filter goes back to the first page');
JS
