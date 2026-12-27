#!/bin/bash
#
# A form with an empty <select> saves, and a validator throw unlocks the form.
#
#   tests/validate-form-empty-select.test.sh
#
# GH-2973: the Directory Groups plugin puts its Browse Directory modal inside
# the host Active Directory form. The modal holds a <select> with no options
# until the user opens it. validateForm() read each field through
# $(e).inputmask('unmaskedvalue'), and for an element with no mask the
# vendored inputmask answers $input.val() (jquery.inputmask.js), which is
# null for a select with no options. val.length then threw. processForm()
# had already locked the form, so Update froze it with nothing saved.
#
# Two checks, one per half of the fix:
#   - validateForm() returns true for a form that holds an empty select.
#   - processForm() unlocks the form when validateForm() throws, so any
#     future throw in a validator fails visibly instead of freezing the form.
#
# Both functions are lifted out of fog.common.js verbatim and run against a
# small jQuery stand-in, so this checks what the code DOES.
#
# Needs node. Skips rather than failing when it is absent, the same as the
# other node-driven tests here.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
COMMON="$REPO/packages/web/management/js/fog/fog.common.js"

[[ -f $COMMON ]] || { echo "ERROR: $COMMON not found" >&2; exit 1; }

command -v node >/dev/null 2>&1 || {
    echo "SKIP: node is not installed"
    exit 0
}

PASS=0
FAIL=0

node_out=$(COMMON="$COMMON" node <<'NODEEOF'
const fs = require('fs');
const common = fs.readFileSync(process.env.COMMON, 'utf8');

// The function assigned at `head`, cut out by brace matching.
function lift(head) {
  const start = common.indexOf(head);
  if (start < 0) {
    return null;
  }
  const open = common.indexOf('{', start);
  let depth = 0;
  let i = open;
  for (; i < common.length; i++) {
    if (common[i] === '{') depth++;
    if (common[i] === '}' && --depth === 0) break;
  }
  return common.slice(start + head.length - 'function'.length, i + 1);
}

// A jQuery stand-in with only what the two functions call. A field is a
// plain object; `value` is what .val() answers.
function wrap(list) {
  const w = {
    length: list.length,
    find: () => wrap(w.fields || []),
    each: (fn) => { list.forEach((el, i) => fn(i, el)); return w; },
    closest: () => wrap([]),
    prop: (name) => list[0] ? list[0][name] : undefined,
    attr: (name) => list[0] && list[0].attrs ? list[0].attrs[name] : undefined,
    val: () => list[0] ? list[0].value : undefined,
    data: () => undefined,
    // The vendored inputmask: no mask on the element -> $input.val().
    inputmask: () => w.val(),
    hasClass: () => false,
    addClass: () => w,
    removeClass: () => w,
    next: () => wrap([]),
    offset: () => undefined,
    insertAfter: () => w,
    animate: () => w,
  };
  return w;
}
const $ = function (x) {
  if (x && x.__wrapper) return x;
  if (typeof x === 'string') return wrap([]);
  return wrap([x]);
};
$.fn = {};
$.debugLog = () => {};
// validateForm() takes the inputmask branch only when the plugin is loaded,
// as it is on every signed-in page.
$.fn.inputmask = function () {};

const vSrc = lift('$.fn.validateForm = function');
const pSrc = lift('$.fn.processForm = function');
if (!vSrc || !pSrc) {
  console.log('FAIL: validateForm or processForm could not be located');
  process.exit(0);
}
// eslint-disable-next-line no-new-func
const validateForm = new Function('$', 'return (' + vSrc + ');')($);
// eslint-disable-next-line no-new-func
// window: processForm() asks it for the conditional fields script, which this
// check does not load.
const processForm = new Function('$', 'FormData', 'window', 'return (' + pSrc + ');')(
  $, function () {}, {}
);

// 1. A form holding an empty select (no options, so .val() is null).
const form = wrap([{}]);
form.__wrapper = true;
form.fields = [
  { value: 'example.com', required: false, attrs: {} },
  { value: null, required: false, attrs: { id: 'directorygroups-browse-domain' } },
];
let ok;
try {
  ok = validateForm.call(form, ':input');
  console.log((ok === true ? 'PASS' : 'FAIL')
    + ': validateForm() accepts a form with an empty select -> ' + ok);
} catch (err) {
  console.log('FAIL: validateForm() throws on an empty select -> ' + err.message);
}

// 1b. A REQUIRED empty select is refused with a message, not a throw.
const rform = wrap([{}]);
rform.__wrapper = true;
rform.fields = [{ value: null, required: true, attrs: {} }];
try {
  const r = validateForm.call(rform, ':input');
  console.log((r === false ? 'PASS' : 'FAIL')
    + ': validateForm() refuses a required empty select -> ' + r);
} catch (err) {
  console.log('FAIL: validateForm() throws on a required empty select -> ' + err.message);
}

// 2. processForm() unlocks the form when the validator throws.
const locks = [];
const pform = wrap([{}]);
pform.__wrapper = true;
pform.attr = () => undefined;
pform.setContainerDisable = (d) => { locks.push(d !== false); };
pform.validateForm = () => { throw new TypeError('validator failure'); };
$.apiCall = () => { locks.push('apiCall'); };
let shown = null;
$.notifyFromAPI = (res) => { shown = res; };
let threw = false;
let cbErr = null;
try {
  processForm.call(pform, (err) => { cbErr = err; }, ':input');
} catch (err) {
  threw = true;
}
const last = locks[locks.length - 1];
console.log((last === false ? 'PASS' : 'FAIL')
  + ': processForm() unlocks the form when validateForm() throws -> locks '
  + JSON.stringify(locks));
// The host AD tab disables its own Update button before processForm() and
// enables it only in the callback. An unlock alone restores it to disabled.
console.log((cbErr instanceof Error ? 'PASS' : 'FAIL')
  + ': processForm() calls back with the error, so the caller re-enables its button -> '
  + (cbErr ? cbErr.message : cbErr));
// The issue asks for "an error is shown": a console line is not shown.
console.log((shown && shown.error ? 'PASS' : 'FAIL')
  + ': processForm() shows the user an error toast -> ' + JSON.stringify(shown));
console.log((threw ? 'PASS' : 'FAIL')
  + ': processForm() still raises the error to the console -> threw ' + threw);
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
