#!/bin/bash
# The export grid and MAC field faults of #3901, run against the shipped
# fog.common.js.
#
# 1. $.escapeHtml() took the number 0 for an empty value, so an export grid
#    showed an empty cell for it. The CSV and JSON files had the 0.
# 2. After a click in the middle of an empty masked field, inputmask moves the
#    cursor to the start in a timeout. A key that came before the timeout was
#    put in the middle of the mask, and the MAC lost a part. The click itself
#    must move the cursor.
#
# Part 2 gives the shipped click handler an input with the cursor where a
# browser puts it. Part 3 clicks and types in a headless browser, with the
# shipped inputmask and the whole of fog.common.js: jsdom has no layout, so
# inputmask sees no cursor in it. The browser is FOG_CHROMIUM, or one on the
# PATH, or one that Playwright installed. Part 3 skips when none starts.
#
# Usage: bash tests/small-ui-faults-3901.test.sh
# Exit status 0 = pass or skip, 1 = fail.
set -eu
cd "$(dirname "$0")/.."

if ! command -v node >/dev/null 2>&1; then
    echo 'SKIP: node is not installed'
    exit 0
fi

node - packages/web/management/js/fog/fog.common.js <<'NODEEOF'
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(process.argv[2], 'utf8');
const lift = (start, end) => {
  const from = source.indexOf(start);
  assert.ok(from !== -1, start + ' is found');
  return source.slice(from, source.indexOf(end, from) + end.length);
};

// 1. A cell of an export grid, through $.fn.registerExportTable().
const grid = {fn: {}, extend: Object.assign};
let columns;
vm.runInNewContext(
  lift('$.escapeHtml = function(', '\n}\n') + lift('$.fn.registerExportTable = function(', '\n};\n'),
  {$: grid, Common: {node: 'snapin', search: ''}, exportButtons: []}
);
grid.fn.registerExportTable.call(
  {registerTable: (onSelect, opts) => { columns = opts.columns; return {}; }},
  [{data: 'allowRemotePull'}, {data: 'timeout'}]
);
columns.forEach(column => {
  const cell = value => column.render(value, 'display');
  assert.equal(cell(0), '0', column.data + ': the number 0 shows');
  assert.equal(cell('0'), '0', column.data + ': the text 0 shows');
  assert.equal(cell(1), '1', column.data + ': 1 shows');
  assert.equal(cell(null), '', column.data + ': null stays empty');
  assert.equal(cell(undefined), '', column.data + ': undefined stays empty');
  assert.equal(cell(''), '', column.data + ': an empty text stays empty');
  assert.equal(cell('<b>'), '&lt;b&gt;', column.data + ': markup is still escaped');
  assert.equal(column.render(0, 'sort'), 0, column.data + ': other types get the value as it is');
});

// 2. The click handler that setupIntegrations() binds.
const handlers = {};
const doc = {
  off: () => doc,
  on: (name, selector, handler) => {
    assert.equal(selector, 'input');
    handlers[name] = handler;
    return doc;
  }
};
const page = target => (target === 'document' ? doc : {data: () => target.mask});
page.inputmask = {defaults: {definitions: {}}};
page.extend = Object.assign;
vm.runInNewContext(
  lift('function setupIntegrations() {', '\n}\n') + 'setupIntegrations();',
  {$: page, Pace: {}, document: 'document'}
);
assert.ok(handlers['click.fogMask'], 'a click handler for masked fields is bound');
// Clicks a field and answers where the cursor is when the handler returns.
const click = (last, start, end, opts = {}) => {
  const input = {
    selectionStart: start,
    selectionEnd: end,
    mask: last === null ? undefined : {
      opts, activeMasksetIndex: 0, masksets: [{lastValidPosition: last}]
    },
    setSelectionRange(from, to) { this.selectionStart = from; this.selectionEnd = to; }
  };
  handlers['click.fogMask'].call(input);
  return [input.selectionStart, input.selectionEnd];
};
assert.deepEqual(click(-1, 8, 8), [0, 0], 'an empty field: the cursor goes to the start');
assert.deepEqual(click(-1, 0, 0), [0, 0], 'an empty field: a cursor at the start stays');
assert.deepEqual(click(7, 14, 14), [8, 8], 'a part typed: the cursor goes behind it');
assert.deepEqual(click(16, 4, 4), [4, 4], 'a click inside the typed text stays');
assert.deepEqual(click(-1, 0, 17), [0, 17], 'a selection stays');
assert.deepEqual(click(null, 5, 5), [5, 5], 'a field with no mask is left alone');
assert.deepEqual(click(-1, 5, 5, {isNumeric: true}), [5, 5], 'a numeric mask is left alone');

console.log('ok  the export grid cells and the click handler');
NODEEOF

work="$(mktemp -d)" || exit 1
trap 'rm -rf "$work"' EXIT
# Prints the page after its scripts ran.
dump() {
    HOME="$work" timeout 60 "$browser" --headless --no-sandbox --disable-gpu \
        --disable-dev-shm-usage --allow-file-access-from-files \
        --user-data-dir="$work/profile" --dump-dom "file://$1" 2>/dev/null </dev/null || true
} 2>/dev/null
echo '<p>started</p>' > "$work/start.html"
started=''
for browser in "${FOG_CHROMIUM:-}" google-chrome chromium chromium-browser \
    "$HOME"/.cache/ms-playwright/chromium_headless_shell-*/*/chrome-headless-shell; do
    command -v "$browser" >/dev/null 2>&1 || continue
    if dump "$work/start.html" | grep started >/dev/null; then
        started=1
        break
    fi
done
if [ -z "$started" ]; then
    echo 'SKIP: no browser starts here; the click in a real field did not run'
    echo 'PASS: small UI faults (#3901)'
    exit 0
fi

js="file://$PWD/packages/web/management/js"
cat > "$work/page.html" <<PAGEEOF
<!doctype html><body><input type="text" id="mac" maxlength="17">
<input type="text" id="key" maxlength="29"><pre id="result">nothing ran</pre>
<script>window.Pace = {track: function(fn) { fn(); }, ignore: function(fn) { fn(); }};</script>
<script src="$js/jquery.min.js"></script>
<script src="$js/bootstrap5.bundle.min.js"></script>
<script src="$js/select2.full.min.js"></script>
<script src="$js/datatables.min.js"></script>
<script src="$js/input-mask/jquery.inputmask.js"></script>
<script src="$js/fog/fog.common.js"></script>
PAGEEOF
cat >> "$work/page.html" <<'PAGEEOF'
<script>
// The cursor is where the press put it, then the click, then each key. All in
// one task, so the timeout of inputmask runs after the last key.
function clickAndType(id, at, text) {
  var field = document.getElementById(id);
  field.focus();
  field.setSelectionRange(at, at);
  field.click();
  text.split('').forEach(function(key) {
    $(field).trigger($.Event('keydown', {keyCode: key.toUpperCase().charCodeAt(0)}));
    $(field).trigger($.Event('keypress', {which: key.charCodeAt(0)}));
  });
  return field.value;
}
$(function() {
  $('#mac').inputmask({mask: Common.masks.mac});
  $.initProductKeyField('#key');
  var got = [
    clickAndType('mac', 8, '02005e'),
    clickAndType('mac', 14, '001122'),
    clickAndType('key', 14, 'bcdfghjkmnpqrtvwxy2346789')
  ];
  document.getElementById('result').textContent = 'typed ' + got.join(' ');
});
</script></body>
PAGEEOF
got="$(dump "$work/page.html" | sed -n 's/.*<pre id="result">\([^<]*\)<.*/\1/p')"
want='typed 02:00:5e:__:__:__ 02:00:5e:00:11:22 bcdfg-hjkmn-pqrtv-wxy23-46789'
if [ "$got" != "$want" ]; then
    echo 'FAIL: a key right after a click in a masked field lands in its place'
    echo "  want: $want"
    echo "  got:  $got"
    exit 1
fi
echo 'ok  a click and then keys, in a browser'
echo 'PASS: small UI faults (#3901)'
