#!/bin/bash
#
# The schema update page shows "completed" only when the update succeeded.
#
#   tests/schema-page-completed-only-on-success.test.sh
#
# GH-2979: the Update button's callback returned early only for
# err.status > 499. SchemaUpdaterPage::indexPost() also answers 403
# (unauthorized), 409 (another update is running) and 400 (a step failed),
# and processForm() passes 'invalid' when the form check fails. Each of those
# hid the database panels and showed the completed panel.
#
# The callback is lifted out of fog.schema.js verbatim and called with each
# error shape, so this checks what it DOES.
#
# Needs node. Skips rather than failing when it is absent, the same as the
# other node-driven tests here.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
SCHEMA="$REPO/packages/web/management/js/fog/schema/fog.schema.js"

[[ -f $SCHEMA ]] || { echo "ERROR: $SCHEMA not found" >&2; exit 1; }

command -v node >/dev/null 2>&1 || {
    echo "SKIP: node is not installed"
    exit 0
}

PASS=0
FAIL=0

node_out=$(SCHEMA="$SCHEMA" node <<'NODEEOF'
const fs = require('fs');
const src = fs.readFileSync(process.env.SCHEMA, 'utf8');

// The callback handed to schemaUpdateForm.processForm(), by brace matching.
const head = 'schemaUpdateForm.processForm(function(err)';
const at = src.indexOf(head);
if (at < 0) {
  console.log('FAIL: the processForm callback could not be located');
  process.exit(0);
}
const start = src.indexOf('function', at);
const open = src.indexOf('{', start);
let depth = 0;
let i = open;
for (; i < src.length; i++) {
  if (src[i] === '{') depth++;
  if (src[i] === '}' && --depth === 0) break;
}
const fnSrc = src.slice(start, i + 1);

function panel(hidden) {
  return {
    hidden,
    addClass() { this.hidden = true; return this; },
    removeClass() { this.hidden = false; return this; },
    prop() { return this; },
  };
}

const cases = [
  ['403 unauthorized', {status: 403}, false],
  ['409 another update is running', {status: 409}, false],
  ['400 a step failed', {status: 400}, false],
  ['500 server fault', {status: 500}, false],
  ["processForm 'invalid'", 'invalid', false],
  ['success (err null)', null, true],
];
for (const [what, err, shouldShow] of cases) {
  const completedupdt = panel(true);
  // eslint-disable-next-line no-new-func
  const cb = new Function(
    'schemaUpdateBtn', 'dbrunningShow', 'dbstoppedShow', 'completedupdt',
    'return (' + fnSrc + ');'
  )(panel(false), panel(false), panel(true), completedupdt);
  cb(err);
  const shown = !completedupdt.hidden;
  console.log((shown === shouldShow ? 'PASS' : 'FAIL')
    + ': ' + what + ' -> completed panel ' + (shown ? 'shown' : 'hidden'));
}
NODEEOF
)
echo "$node_out"
while IFS= read -r line; do
    case "$line" in
        PASS:*) PASS=$((PASS + 1)) ;;
        FAIL:*) FAIL=$((FAIL + 1)) ;;
    esac
done <<< "$node_out"

echo
echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]] || exit 1
