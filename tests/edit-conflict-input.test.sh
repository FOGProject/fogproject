#!/bin/bash
#
# Which input does an edit-save 409 conflict belong to? (#2748)
#
# fogEditConflictInput(c) finds the form input for a conflicting field. An
# input declares the model key it writes with data-fog-field; that wins. An
# input with data-fog-no-field is never an answer. With no declaration the old
# guess applies: the posted names whose value hashes to "yours", kept only
# when changed from the loaded value, and only exactly one.
#
# This EXECUTES the real code. It lifts fogEditConflictChanged,
# fogEditConflictInput, fogEditConflictSettable and fogEditConflictAfter out
# of fog.common.js and runs them on a real DOM (jsdom) with the real jQuery
# from packages/web/management/js. A grep for the attribute name would pass on
# a client that never reads it.
#
# jsdom is not part of the repo. It is found from FOG_JSDOM_PATH (a
# node_modules directory, or the jsdom package directory), then from the
# repo, ~/.npm/_npx and the global npm root. When node or jsdom is missing the
# test FAILS if CI is set, and prints SKIP otherwise.
#
# Usage: bash tests/edit-conflict-input.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
JS="$ROOT/packages/web/management/js/fog/fog.common.js"
JQ="$ROOT/packages/web/management/js/jquery.min.js"

# Missing tooling: a failure in CI (a green that ran nothing is the bug),
# a skip on a developer box.
missing() {
    if [ -n "${CI:-}" ]; then
        echo "FAIL: $1"
        exit 1
    fi
    echo "SKIP: $1"
    exit 0
}

command -v node >/dev/null 2>&1 || missing "node is not installed"
[ -f "$JS" ] || { echo "FAIL: fog.common.js not found at $JS"; exit 1; }
[ -f "$JQ" ] || { echo "FAIL: jquery.min.js not found at $JQ"; exit 1; }

export FOG_TEST_ROOT="$ROOT"
node - "$JS" "$JQ" <<'NODEEOF'
const fs = require('fs');
const path = require('path');
const os = require('os');
const cp = require('child_process');

function missing(msg) {
  if (process.env.CI) {
    console.log('FAIL: ' + msg);
    process.exit(1);
  }
  console.log('SKIP: ' + msg);
  process.exit(0);
}

// Find jsdom.
function findJsdom() {
  const roots = [];
  if (process.env.FOG_JSDOM_PATH) {
    roots.push(process.env.FOG_JSDOM_PATH);
    roots.push(path.join(process.env.FOG_JSDOM_PATH, 'node_modules'));
  }
  roots.push(process.env.FOG_TEST_ROOT);
  const npx = path.join(os.homedir(), '.npm', '_npx');
  try {
    fs.readdirSync(npx).forEach(function(d) {
      roots.push(path.join(npx, d, 'node_modules'));
    });
  } catch (e) { /* no npx cache */ }
  try {
    roots.push(cp.execSync('npm root -g', {stdio: ['ignore', 'pipe', 'ignore']})
      .toString().trim());
  } catch (e) { /* no npm */ }
  for (const r of roots) {
    try {
      return require(require.resolve('jsdom', {paths: [r]}));
    } catch (e) { /* try the next root */ }
    try {
      if (fs.existsSync(path.join(r, 'package.json'))
        && /jsdom/.test(fs.readFileSync(path.join(r, 'package.json'), 'utf8'))) {
        return require(r);
      }
    } catch (e) { /* try the next root */ }
  }
  return null;
}

const jsdom = findJsdom();
if (!jsdom) {
  missing('jsdom was not found (set FOG_JSDOM_PATH, or npm install jsdom)');
}

// Lift a whole top-level function by name, brace-matched.
const src = fs.readFileSync(process.argv[2], 'utf8');
function lift(name) {
  const start = src.indexOf('\nfunction ' + name + '(');
  if (start < 0) {
    console.log('FAIL: ' + name + ' was not found in fog.common.js');
    process.exit(1);
  }
  let i = src.indexOf('{', start), depth = 0;
  for (; i < src.length; i++) {
    if (src[i] === '{') { depth++; }
    if (src[i] === '}' && --depth === 0) { break; }
  }
  return src.slice(start + 1, i + 1);
}
// The resolver, from its first helper to the modal: the functions above, the
// tab helper, and $.editConflicts, which reads tab= from the request URL.
const rStart = src.indexOf('// Call a jQuery callback option');
const rEnd = src.indexOf('// The modal: one row per field');
if (rStart < 0 || rEnd < rStart || src.indexOf('$.editConflicts = function', rStart) < 0) {
  console.log('FAIL: the edit conflict resolver was not found in fog.common.js');
  process.exit(1);
}
const code = src.slice(rStart, rEnd);
['fogEditConflictChanged', 'fogEditConflictInput', 'fogEditConflictSettable',
  'fogEditConflictAfter', 'fogEditConflictTab'].forEach(function(name) {
  lift(name); // each one must exist on its own
});

const dom = new jsdom.JSDOM('<!doctype html><body></body>', {
  runScripts: 'outside-only'
});
const win = dom.window;
win.eval(fs.readFileSync(process.argv[3], 'utf8'));
win.eval(code + '\nwindow.__fn = {input: fogEditConflictInput,'
  + ' settable: fogEditConflictSettable, after: fogEditConflictAfter};');
// The modal is a stub that records what $.editConflicts hands it.
let modal = null;
win.$.editConflictModal = function(res, onApply, onCancel) {
  modal = {res: res, onApply: onApply, onCancel: onCancel};
};
const fn = win.__fn;
const $ = win.$;

let failures = 0;
function check(name, cond) {
  if (cond) {
    console.log('ok  ' + name);
  } else {
    console.log('FAIL: ' + name);
    failures++;
  }
}
function page(html) {
  win.document.body.innerHTML = '<div id="ajaxPageWrapper">' + html + '</div>';
}
function el(id) {
  return win.document.getElementById(id);
}
// The conflict as the server sends it: the model key and the hash guess.
function conflict(field, inputs, extra) {
  return Object.assign({field: field, inputs: inputs}, extra || {});
}

// 1. A declared input wins over a changed hash twin.
page('<input id="a" name="image" data-fog-field="imageID" value="1">'
  + '<input id="b" name="other" value="1">');
el('a').value = '2';
el('b').value = '2';
let got = fn.input(conflict('imageID', ['other']));
check('declared input wins over a changed hash twin',
  got.length === 1 && got[0] === el('a'));

// 2. A declared input that is unchanged is still chosen.
page('<input id="a" name="image" data-fog-field="imageID" value="1">');
got = fn.input(conflict('imageID', []));
check('declared input is chosen when unchanged',
  got.length === 1 && got[0] === el('a'));

// 3. A declared select is chosen as well as an input.
page('<select id="s" name="dev" data-fog-field="kernelDevice">'
  + '<option value="">-</option><option value="x">x</option></select>');
got = fn.input(conflict('kernelDevice', []));
check('declared select is chosen', got.length === 1 && got[0] === el('s'));

// 4. data-fog-no-field is never chosen: declared path.
page('<input id="n" name="n" data-fog-field="imageID" data-fog-no-field'
  + ' value="1">');
got = fn.input(conflict('imageID', []));
check('opt-out input is never chosen by declaration', got.length === 0);

// 5. data-fog-no-field is never chosen: hash path.
page('<input id="n" name="n" data-fog-no-field value="1">');
el('n').value = '2';
got = fn.input(conflict('imageID', ['n']));
check('opt-out input is never chosen by the hash match', got.length === 0);

// 6. Zero declared: the changed hash match is chosen.
page('<input id="b" name="other" value="1"><input id="c" name="x" value="1">');
el('b').value = '2';
got = fn.input(conflict('imageID', ['other', 'x']));
check('no declaration falls back to the changed hash match',
  got.length === 1 && got[0] === el('b'));

// 7. Zero declared, and the only hash match is untouched: not chosen.
page('<input id="b" name="other" value="1">');
got = fn.input(conflict('imageID', ['other']));
check('no declaration: an untouched hash twin is not chosen', got.length === 0);

// 8. Two inputs declare the same key: none (safe fallback). One of them is
// changed and named by the hash guess, so a client with no declared branch
// would choose it: this case is red unless the fail-safe is real.
page('<input id="a" name="a" data-fog-field="imageID" value="1">'
  + '<input id="b" name="b" data-fog-field="imageID" value="1">');
el('a').value = '2';
got = fn.input(conflict('imageID', ['a']));
check('two declared inputs choose none, even with one changed hash match',
  got.length === 0);

// 9. A declaration for another key does not match, and the odd key is safe.
page('<input id="a" name="a" data-fog-field="imageID" value="1">'
  + '<input id="q" name="q" data-fog-field="a&quot;]b" value="1">');
check('a declaration for another key is not chosen',
  fn.input(conflict('hostname', [])).length === 0);
got = fn.input(conflict('a"]b', []));
check('a key with a quote and bracket matches by attribute value',
  got.length === 1 && got[0] === el('q'));

// 10. Outside #ajaxPageWrapper is not searched.
win.document.body.innerHTML = '<input id="o" data-fog-field="imageID">'
  + '<div id="ajaxPageWrapper"></div>';
check('an input outside the page wrapper is not chosen',
  fn.input(conflict('imageID', [])).length === 0);

// 10b. The same key declared in two tabs: the posted tab's input wins.
const twoTabs = '<form id="f1" action="../index.php?node=host&amp;sub=edit'
  + '&amp;id=1&amp;tab=host-general"><input id="a" name="a"'
  + ' data-fog-field="description" value="1"></form>'
  + '<form id="f2" action="../index.php?node=host&amp;sub=edit'
  + '&amp;id=1&amp;tab=host-other"><input id="b" name="b"'
  + ' data-fog-field="description" value="1"></form>';
page(twoTabs);
got = fn.input(conflict('description', []), 'host-other');
check('same key in two tabs: the posted tab wins',
  got.length === 1 && got[0] === el('b'));
got = fn.input(conflict('description', []), 'host-general');
check('same key in two tabs: the other posted tab wins',
  got.length === 1 && got[0] === el('a'));
check('same key in two tabs, no posted tab: none',
  fn.input(conflict('description', [])).length === 0);
check('same key in two tabs, a tab with neither: none',
  fn.input(conflict('description', []), 'host-third').length === 0);
page(twoTabs.replace('data-fog-field="description" value="1"></form>'
  + '<form id="f2"', 'value="1"></form><form id="f2"'));
got = fn.input(conflict('description', []), 'host-general');
check('one declared input outside the posted tab is still the answer',
  got.length === 1 && got[0] === el('b'));

// 10c. A malformed tab= in a form action does not throw, and matches no tab.
page('<form action="../index.php?node=host&amp;sub=edit&amp;tab=%E0%A4%A">'
  + '<input id="a" name="a" data-fog-field="description" value="1"></form>'
  + '<form action="../index.php?node=host&amp;sub=edit&amp;tab=host-other">'
  + '<input id="b" name="b" data-fog-field="description" value="1"></form>');
let threw = false;
try {
  got = fn.input(conflict('description', []), 'host-other');
} catch (e) {
  threw = true;
}
check('a malformed tab= in an action does not throw', !threw);
check('a malformed tab= in one action: the other form still matches the tab',
  !threw && got.length === 1 && got[0] === el('b'));

// 10d. $.editConflicts reads tab= from the request URL and hands it on.
// The cancel path marks the input it chose.
function cancelWith(url) {
  modal = null;
  $.editConflicts(
    {status: 409, responseJSON: {conflicts: [conflict('description', [])]}},
    {fields: {}, lists: {}},
    {url: url},
    function() {}
  );
  modal.onCancel();
}
page(twoTabs);
cancelWith('../index.php?node=host&sub=edit&id=1&tab=host-other');
check('$.editConflicts with tab=host-other marks the input of that tab',
  el('b').classList.contains('is-invalid') && !el('a').classList.contains('is-invalid'));
page(twoTabs);
cancelWith('../index.php?node=host&sub=edit&id=1&tab=host-general');
check('$.editConflicts with tab=host-general marks the input of that tab',
  el('a').classList.contains('is-invalid') && !el('b').classList.contains('is-invalid'));
page(twoTabs);
cancelWith('../index.php?node=host&sub=edit&id=1');
check('$.editConflicts with no tab= marks neither of two declared inputs',
  !el('a').classList.contains('is-invalid') && !el('b').classList.contains('is-invalid'));
// The apply path (Take theirs) sets the input of the posted tab only.
page(twoTabs);
modal = null;
win.$.ajax = function(retry) {
  retry.success.call({}, {base: {fields: {}}});
};
$.editConflicts(
  {status: 409, responseJSON: {conflicts: [conflict('description', [], {
    theirs: 'theirs', theirsHash: 'th', yoursHash: 'yh'
  })]}},
  {fields: {}, lists: {}},
  {url: '../index.php?node=host&sub=edit&id=1&tab=host-other'},
  function() {}
);
modal.onApply(['theirs']);
check('$.editConflicts Take theirs sets the input of the posted tab only',
  el('b').value === 'theirs' && el('a').value === '1');

// 11. A declared secret conflict: fogEditConflictAfter touches nothing.
page('<input id="p" name="ldapPass" data-fog-field="bindPass" value="mine">');
const base = {fields: {bindPass: 'yoursHash'}};
const c = conflict('bindPass', [], {
  secret: true, theirs: 'theirs', theirsHash: 'theirsHash'
});
fn.after([{conflict: c}], base, {base: {fields: {}}});
check('declared secret conflict leaves the input untouched',
  el('p').value === 'mine');
check('declared secret conflict leaves the baseline untouched',
  base.fields.bindPass === 'yoursHash');

// 12. Take theirs on a declared input sets it and moves the baseline.
page('<input id="d" name="desc" data-fog-field="description" value="old">');
el('d').value = 'mine';
const base2 = {fields: {description: 'yoursHash'}};
fn.after([{conflict: conflict('description', [], {
  theirs: 'theirs', theirsHash: 'theirsHash'
})}], base2, {base: {fields: {}}});
check('Take theirs sets the declared input',
  el('d').value === 'theirs' && base2.fields.description === 'theirsHash');

// 13. A declared password input is refused by fogEditConflictSettable.
page('<input id="w" type="password" data-fog-field="pass" value="">');
check('a declared password input is refused as not settable',
  !fn.settable(fn.input(conflict('pass', []))));

// 14. A declared disabled input never posts, so it is refused too.
page('<input id="x" name="x" data-fog-field="tlsPin" value="1" disabled>');
got = fn.input(conflict('tlsPin', []));
check('a declared disabled input is found', got.length === 1);
check('a declared disabled input is refused as not settable',
  !fn.settable(got));
page('<input id="x" name="x" data-fog-field="tlsPin" value="1">');
check('a declared enabled input is settable',
  fn.settable(fn.input(conflict('tlsPin', []))));

// 14b. Inputs inside a hidden section are not candidates. Printer repeats a
// name in each type section and hides (d-none) the ones the type does not
// use. processForm disables EVERY input of the form while a save runs, and the
// 409 is handled then, so disabled cannot be the test.
const sections = '<div class="printer-type-section local d-none">'
  + '<div><input id="a" name="port" data-fog-field="port" value="1"></div></div>'
  + '<div class="printer-type-section iprint">'
  + '<div><input id="b" name="port" data-fog-field="port" value="1"></div></div>';
// (a) every input disabled, as processForm leaves them.
page(sections);
$(win.document).find(':input').prop('disabled', true);
got = fn.input(conflict('port', []));
check('every input disabled, one copy in a hidden section: the visible one is chosen',
  got.length === 1 && got[0] === el('b'));
// (b) all re-enabled, as the success callback leaves them.
$(win.document).find(':input').prop('disabled', false);
got = fn.input(conflict('port', []));
check('all re-enabled, one copy in a hidden section: the visible one is chosen',
  got.length === 1 && got[0] === el('b'));
// (c) the boot-file shape: the input itself has d-none, its parent is visible.
page('<div class="fog-bootfile"><input id="k" name="kernel" class="d-none"'
  + ' data-fog-field="kernel" value="x"></div>');
got = fn.input(conflict('kernel', []));
check('the declared input itself has d-none and its parent is visible: it is chosen',
  got.length === 1 && got[0] === el('k'));

// 15. Take theirs on a boot-file field moves its picker too, without running
// the picker's own change handler (which would write back into the input).
// Each case starts from the opposite visibility, so the d-none checks bite.
// `manual` is the user's starting state: the picker on "Enter a name
// manually", the typed box shown, and the server's note present.
function bootFile(manual) {
  page('<div class="fog-bootfile"><select id="kernel-picker" class="fog-bootfile-picker"'
    + ' data-target="kernel"><option value="bzImage">bzImage</option>'
    + '<option value="arm_Image">arm_Image</option>'
    + '<option value="__fog_manual__">manual</option></select>'
    + '<input type="text" id="kernel" name="kernel" class="fog-bootfile-value'
    + (manual ? '' : ' d-none') + '" data-fog-field="kernel" value="x">'
    + (manual ? '<small class="fog-bootfile-note">not recognized</small>' : '')
    + '</div>');
  el('kernel-picker').value = manual ? '__fog_manual__' : 'bzImage';
  el('kernel').value = manual ? 'typed_Image' : 'bzImage';
}
let pickerHandlerRan = false;
$(win.document).on('change.fogBootFile', '.fog-bootfile-picker', function() {
  pickerHandlerRan = true;
});
bootFile(true);
fn.after([{conflict: conflict('kernel', [], {theirs: 'arm_Image', theirsHash: 'h'})}],
  {fields: {kernel: 'y'}}, {base: {fields: {}}});
check('Take theirs on a kernel moves its picker to their file and hides the typed box',
  el('kernel').value === 'arm_Image' && el('kernel-picker').value === 'arm_Image'
  && el('kernel').classList.contains('d-none'));
check('the stale "not recognized" note is removed for a recognized file',
  !win.document.querySelector('.fog-bootfile-note'));
bootFile(false);
fn.after([{conflict: conflict('kernel', [], {theirs: 'custom_Image', theirsHash: 'h'})}],
  {fields: {kernel: 'y'}}, {base: {fields: {}}});
check('Take theirs with a file the picker lacks shows the typed box',
  el('kernel').value === 'custom_Image' && el('kernel-picker').value === '__fog_manual__'
  && !el('kernel').classList.contains('d-none'));
bootFile(true);
fn.after([{conflict: conflict('kernel', [], {theirs: 'other_Image', theirsHash: 'h'})}],
  {fields: {kernel: 'y'}}, {base: {fields: {}}});
check('the "not recognized" note stays when their file is not offered either',
  el('kernel').value === 'other_Image'
  && !!win.document.querySelector('.fog-bootfile-note'));
check('the picker\'s own change handler never ran', !pickerHandlerRan);
$(win.document).off('change.fogBootFile');

console.log(failures ? 'FAILED: ' + failures + ' check(s)' : 'all checks passed');
process.exit(failures ? 1 : 0);
NODEEOF
exit $?
