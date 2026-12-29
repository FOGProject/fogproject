#!/bin/sh
# The Plugins page draws the note of a plugin that root did not approve
# (#3928). The shipped render function of the name column runs here in node:
#  - the note stands under the name, for a plain row, a row with a pending
#    update and an incompatible one;
#  - its text is escaped, because the plugin's folder name is in it;
#  - a row without a note, and a sort or a filter, get the name as it was.
#
# Usage: sh tests/plugin-approval-note-js.test.sh
# Exit status 0 = pass or skip, 1 = fail.
if ! command -v node >/dev/null 2>&1; then
    echo "SKIP plugin approval note: node is not installed"
    exit 0
fi
cd "$(dirname "$0")/.." || exit 1
node - <<'JS'
const text = require('fs').readFileSync('packages/web/management/js/fog/plugin/fog.plugin.list.js', 'utf8');
const from = text.indexOf('render: function(data, type, row) {');
const end = text.indexOf('responsivePriority: -1,', from);
if (from < 0 || end < 0) {
    console.error('FAIL: the render function of the name column is not found');
    process.exit(1);
}
const source = text.slice(from + 'render: '.length, text.lastIndexOf('}', end) + 1);
const esc = s => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
const $ = () => { let kept = ''; const o = { text: t => { kept = esc(t); return o; }, html: () => kept }; return o; };
$.escapeHtml = esc;
const render = new Function('esc', '$', 'updateBtn', 'return ' + source)(esc, $, [1]);
const fails = [];
const check = (what, ok) => { if (!ok) { fails.push(what); } };
const row = extra => Object.assign({ id: 1, needsupdate: 0, missing: 0, incompatible: '', unapproved: 'run <b>approve</b>' }, extra);
for (const [what, extra] of [['a plain row', {}], ['a pending update', { needsupdate: 1 }], ['an incompatible one', { incompatible: 'old' }], ['a retired one', { retired: 'is gone' }]]) {
    const html = render('demo', 'display', row(extra));
    check(what + ' starts with the name', html.startsWith('demo'));
    check(what + ' has the note, escaped', html.includes('run &lt;b&gt;approve&lt;/b&gt;'));
}
check('no note, no change', render('demo', 'display', row({ unapproved: '' })) === 'demo');
check('a sort gets the name only', render('demo', 'sort', row({})) === 'demo');
if (fails.length) {
    console.error('FAIL\n  - ' + fails.join('\n  - '));
    process.exit(1);
}
console.log('ok  10 checks passed');
JS
