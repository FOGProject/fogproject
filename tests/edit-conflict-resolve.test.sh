#!/bin/bash
#
# An edit-save 409 that lists its conflicts is resolved in place.
#
# A save whose changed field another writer also changed answers 409 with
# `conflicts`. fog.common.js asks Keep mine or Take theirs per field and posts
# the same request again with the page baseline moved:
#
#   Keep mine    the field's baseline becomes theirsHash (the re-post overwrites)
#   Take theirs  the field's baseline becomes yoursHash (the re-post skips it);
#                after it succeeds, the baseline becomes theirsHash
#
# This EXECUTES the real code. It lifts the resolver functions, $.editConflicts
# and the edit-baseline $.ajaxPrefilter out of fog.common.js, and drives the
# real prefilter the way $.apiCall does: a stub $.ajax runs the captured
# prefilter on each request, then answers it from a script. The modal is a
# stub that answers with scripted choices, or cancels. The ordering is the
# property under test (which hash is posted on which round, when the caller's
# error handler runs), so a grep for the strings would pass on a swap.
#
# The DOM-touching helper fogEditConflictInput gets an empty jQuery set here;
# the DOM path is covered in the lab.
#
# Usage: bash tests/edit-conflict-resolve.test.sh
# Exit status 0 = pass, 1 = fail.

set -u

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
JS="$ROOT/packages/web/management/js/fog/fog.common.js"

fail=0
ok()   { echo "ok  $1"; }
bad()  { echo "FAIL: $1"; fail=1; }

# Missing tooling: a failure in CI (a green that ran nothing is the bug),
# a skip on a developer box. The same helper as edit-conflict-input.test.sh.
missing() {
    if [ -n "${CI:-}" ]; then
        echo "FAIL: $1"
        exit 1
    fi
    echo "SKIP: $1"
    exit 0
}

command -v node >/dev/null 2>&1 || missing "node is not installed"

[ -f "$JS" ] || { bad "fog.common.js not found at $JS"; exit 1; }

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT

# Lift the resolver (from its first helper to the modal) and the prefilter.
node - "$JS" "$WORK/resolver.js" "$WORK/prefilter.js" <<'NODEEOF'
const fs = require('fs');
const src = fs.readFileSync(process.argv[2], 'utf8');
const rStart = src.indexOf('// Call a jQuery callback option');
const rEnd = src.indexOf('// The modal: one row per field');
if (rStart < 0 || rEnd < rStart || src.indexOf('$.editConflicts = function', rStart) < 0) {
  console.error('EXTRACT-FAIL: the edit conflict resolver was not found');
  process.exit(2);
}
const pSig = "$.ajaxPrefilter(function(opts, orig, jqXHR) {";
const pStart = src.indexOf(pSig);
const pEnd = src.indexOf('\n});', pStart);
if (pStart < 0 || pEnd < 0 || src.indexOf("fog-edit-base", pStart) < 0) {
  console.error('EXTRACT-FAIL: the edit baseline prefilter was not found');
  process.exit(2);
}
fs.writeFileSync(process.argv[3], src.slice(rStart, rEnd));
fs.writeFileSync(process.argv[4], src.slice(pStart, pEnd + 4));
NODEEOF
[ $? -eq 0 ] || { bad "could not extract the edit conflict code from fog.common.js"; exit 1; }

node - "$WORK/resolver.js" "$WORK/prefilter.js" <<'NODEEOF'
const fs = require('fs');
const vm = require('vm');

let failures = 0;
function check(name, cond) {
  if (cond) {
    console.log('ok  ' + name);
  } else {
    console.log('FAIL: ' + name);
    failures++;
  }
}

// ---- stubs -----------------------------------------------------------------
// An empty jQuery set: every chain call answers the set, nothing is found.
const emptySet = {
  length: 0,
  find() { return fakeInputs.length ? coll(fakeInputs) : emptySet; },
  filter() { return emptySet; },
  first() { return emptySet; },
  addClass() { return emptySet; },
  removeClass() { return emptySet; },
  one() { return emptySet; },
  is() { return false; },
  val() { return emptySet; },
  trigger() { return emptySet; },
  data(key, val) {
    if (this.store && arguments.length > 1) { this.store[key] = val; }
    return this.store ? this.store[key] : undefined;
  }
};
// The form's inputs, as fake elements. A collection answers find/filter the
// way jQuery does: filter runs the callback with `this` set to each element.
let fakeInputs = [];
const valCalls = [];
function coll(els) {
  const c = {
    length: els.length,
    find() { return c; },
    filter(fn) { return coll(els.filter(function(e) { return fn.call(e); })); },
    first() { return coll(els.slice(0, 1)); },
    addClass() { return c; },
    removeClass() { return c; },
    one() { return c; },
    is(sel) {
      return els.some(function(e) {
        return (sel.indexOf(':checkbox') >= 0 && e.type === 'checkbox')
          || (sel.indexOf(':radio') >= 0 && e.type === 'radio')
          || (sel.indexOf(':file') >= 0 && e.type === 'file')
          || (sel.indexOf('password') >= 0 && e.type === 'password');
      });
    },
    // Like jQuery: no argument reads the first element. An element may
    // `accept` a value the way a real control would (a select without the
    // option holds nothing; a one-line input drops newlines).
    val(v) {
      if (arguments.length === 0) { return els.length ? els[0].value : undefined; }
      els.forEach(function(e) { valCalls.push([e.name, v]); e.value = e.accept ? e.accept(v) : v; });
      return c;
    },
    prop(k, v) { els.forEach(function(e) { e[k] = v; }); return c; },
    // fogEditConflictSettable reads the state recorded before a form lock.
    // No fake input was locked, so there is no record.
    data() { return undefined; },
    // No fake is a boot-file field; edit-conflict-input.test.sh covers those.
    hasClass() { return false; },
    trigger() { return c; }
  };
  return c;
}
// No fake declares data-fog-field or data-fog-no-field: this test covers the
// hash guess. The declaration is covered by edit-conflict-input.test.sh.
function noAttr(el) {
  el.hasAttribute = function() { return false; };
  el.getAttribute = function() { return null; };
  return el;
}
function fake(name, value, defaultValue) {
  return noAttr({ name: name, type: 'text', tagName: 'INPUT', value: value, defaultValue: defaultValue });
}
const elStore = {};
function wrap(x) {
  return Object.assign(Object.create(emptySet), { store: x === el ? elStore : null });
}

let el = null;
const prefilters = [];
global.window = {};
global.document = {
  getElementById(id) { return id === 'fog-edit-base' ? el : null; }
};
global.$ = function(x) { return x === undefined ? emptySet : wrap(x); };
$.extend = function(target) {
  for (let i = 1; i < arguments.length; i++) { Object.assign(target, arguments[i]); }
  return target;
};
$.ajaxPrefilter = function(fn) { prefilters.push(fn); };

let ajaxScript = [];
let posts = [];
// jQuery's order: the prefilter runs on a copy of the options, then the
// request is sent and answered.
$.ajax = function(orig) {
  const opts = $.extend({}, orig);
  const doneFns = [];
  const jqXHR = { done(fn) { doneFns.push(fn); return jqXHR; } };
  prefilters.forEach(function(fn) { fn(opts, orig, jqXHR); });
  posts.push(opts);
  const answer = ajaxScript.shift();
  if (!answer) { throw new Error('no scripted answer for post ' + posts.length); }
  if (answer.status === 200) {
    // jQuery attaches s.success after the prefilters ran, so a prefilter's
    // done() (the baseline merge) runs before the caller's success.
    doneFns.forEach(function(fn) { fn(answer.data); });
    [].concat(opts.success || []).forEach(function(fn) { fn.call(opts, answer.data); });
  } else {
    const xhr = { status: answer.status, responseJSON: answer.json };
    [].concat(opts.error || []).forEach(function(fn) { fn.call(opts, xhr, 'error', 'x'); });
  }
};

let modalScript = [];
let modalCalls = 0;
$.editConflictModal = function(res, onApply, onCancel) {
  modalCalls++;
  const next = modalScript.shift();
  if (next === 'cancel') { onCancel(); } else { onApply(next); }
};

for (const f of [process.argv[2], process.argv[3]]) {
  vm.runInThisContext(fs.readFileSync(f, 'utf8'), { filename: f });
}
check('premise: the edit baseline prefilter registered', prefilters.length === 1);

// ---- the rig -----------------------------------------------------------------
function conflict(field, n) {
  n = n || '';
  return {
    field: field, label: field, yours: 'mine' + n, theirs: 'theirs' + n,
    yoursHash: 'Y' + field + n, theirsHash: 'T' + field + n, baseHash: 'B' + field
  };
}
function body(conflicts) {
  return { error: 'Another user changed it.', title: 'Fail', conflicts: conflicts, labels: {} };
}
const R409 = function(json) { return { status: 409, json: json }; };
const ROK = { status: 200, data: { msg: 'ok' } };

// One run: a fresh page baseline, then one save the way $.apiCall sends it.
function run(answers, choices, errorFn) {
  posts = [];
  modalCalls = 0;
  ajaxScript = answers.slice();
  modalScript = choices.slice();
  elStore.fogBase = undefined;
  el = {
    getAttribute(n) { return n === 'data-node' ? 'host' : '1'; },
    textContent: JSON.stringify({
      fields: { description: 'h0', name: 'h0', f1: 'h0', f2: 'h0' },
      lists: { permissions: ['a', 'b', 'c'] },
      keyId: 'k', at: '2026-01-01 00:00:00'
    })
  };
  const st = { success: 0, error: 0 };
  $.ajax({
    url: '?node=host&sub=edit&id=1',
    type: 'post',
    data: 'description=mine',
    success: function() { st.success++; },
    error: errorFn ? function() { errorFn(st); } : function() { st.error++; }
  });
  st.posts = posts.slice();
  st.base = elStore.fogBase;
  st.modals = modalCalls;
  return st;
}
function sent(opts) {
  return JSON.parse(new URLSearchParams(opts.data).get('fog_base'));
}

// ---- keep mine -----------------------------------------------------------------
let s = run([R409(body([conflict('description')])), ROK], [['mine']]);
check('keep mine: the save is posted twice', s.posts.length === 2);
check('keep mine: the first post carries the page baseline', sent(s.posts[0]).fields.description === 'h0');
check('keep mine: the re-post carries theirsHash', sent(s.posts[1]).fields.description === 'Tdescription');
check('keep mine: the modal opened once', s.modals === 1);
check('keep mine: the caller\'s success ran once, the error handler not', s.success === 1 && s.error === 0);
check('keep mine: the baseline stays theirsHash', s.base.fields.description === 'Tdescription');

// ---- take theirs ---------------------------------------------------------------
s = run([R409(body([conflict('description')])), ROK], [['theirs']]);
check('take theirs: the re-post carries yoursHash', s.posts.length === 2 && sent(s.posts[1]).fields.description === 'Ydescription');
check('take theirs, no input to update: the baseline stays yoursHash after success', s.base.fields.description === 'Ydescription');
check('take theirs: the error handler did not run', s.error === 0 && s.success === 1);

// ---- mixed -------------------------------------------------------------------
s = run([R409(body([conflict('f1'), conflict('f2')])), ROK], [['mine', 'theirs']]);
check('mixed: the first field posts theirsHash (keep mine)', sent(s.posts[1]).fields.f1 === 'Tf1');
check('mixed: the second field posts yoursHash (take theirs)', sent(s.posts[1]).fields.f2 === 'Yf2');
check('mixed: with no input to update, the taken field stays yoursHash', s.base.fields.f1 === 'Tf1' && s.base.fields.f2 === 'Yf2');
check('mixed: a field not in the conflict keeps its baseline', sent(s.posts[1]).fields.name === 'h0');

// ---- take all ------------------------------------------------------------------
s = run([R409(body([conflict('f1'), conflict('f2')])), ROK], [['theirs', 'theirs']]);
check('take all: every field posts yoursHash', sent(s.posts[1]).fields.f1 === 'Yf1' && sent(s.posts[1]).fields.f2 === 'Yf2');
check('take all: with no inputs to update, every field stays yoursHash', s.base.fields.f1 === 'Yf1' && s.base.fields.f2 === 'Yf2');

// ---- cancel ---------------------------------------------------------------------
s = run([R409(body([conflict('description')]))], ['cancel']);
check('cancel: no re-post', s.posts.length === 1);
check('cancel: the caller\'s error handler runs exactly once', s.error === 1 && s.success === 0);
check('cancel: the baseline is untouched', s.base.fields.description === 'h0');
let order = [];
s = run([R409(body([conflict('description')]))], ['cancel'], function() { order.push('a'); });
check('cancel: a caller\'s error function that takes the state still runs once', order.length === 1);

// ---- a second 409 during the re-post ---------------------------------------------
s = run(
  [R409(body([conflict('description')])), R409(body([conflict('description', '2')])), ROK],
  [['mine'], ['theirs']]
);
check('second 409: the modal opens again', s.modals === 2);
check('second 409: a third post is issued', s.posts.length === 3);
check('second 409: the second round carries its own choice and hashes', sent(s.posts[2]).fields.description === 'Ydescription2');
check('second 409: the first re-post carried keep mine', sent(s.posts[1]).fields.description === 'Tdescription');
check('second 409: the caller\'s error handler never ran', s.error === 0 && s.success === 1);
check('second 409: with no input to update, the baseline stays the second yoursHash', s.base.fields.description === 'Ydescription2');
s = run(
  [R409(body([conflict('description')])), R409(body([conflict('description', '2')]))],
  [['mine'], 'cancel']
);
check('second 409, then cancel: the caller\'s error handler runs once', s.posts.length === 2 && s.modals === 2 && s.error === 1);

// ---- an old server ------------------------------------------------------------------
s = run([R409({ error: 'Another user changed description.', title: 'Fail' })], []);
check('old server: the modal never opens', s.modals === 0);
check('old server: the caller\'s error handler runs once, no re-post', s.error === 1 && s.posts.length === 1);
s = run([R409(body([]))], []);
check('an empty conflicts list is the old behavior', s.modals === 0 && s.error === 1);
s = run([R409(body([{ field: 7 }]))], []);
check('a conflict with no field name is the old behavior', s.modals === 0 && s.error === 1);

// ---- not a 409 -------------------------------------------------------------------------
s = run([{ status: 500, json: body([conflict('description')]) }], []);
check('a 500: no modal, the caller\'s error handler runs once', s.modals === 0 && s.error === 1 && s.posts.length === 1);
s = run([{ status: 400, json: { error: 'bad', title: 'Fail' } }], []);
check('a 400: no modal, the caller\'s error handler runs once', s.modals === 0 && s.error === 1);

// ---- a list conflict ------------------------------------------------------------------
function listConflict() {
  return {
    field: 'permissions', label: 'permissions', list: true,
    yours: { added: ['d'], removed: ['a'] },
    theirs: { added: ['e'], removed: ['b'] }
  };
}
s = run([R409(body([listConflict()])), ROK], [['mine']]);
check('list, keep mine: the posted baseline list is theirs applied to the page list', JSON.stringify(sent(s.posts[1]).lists.permissions) === JSON.stringify(['a', 'c', 'e']));
check('list, keep mine: the list stays theirs after success', JSON.stringify(s.base.lists.permissions) === JSON.stringify(['a', 'c', 'e']));
s = run([R409(body([listConflict()])), ROK], [['theirs']]);
check('list, take theirs: the posted baseline list is the posted list', JSON.stringify(sent(s.posts[1]).lists.permissions) === JSON.stringify(['b', 'c', 'd']));
check('list, take theirs: the baseline list stays the posted list after success', JSON.stringify(s.base.lists.permissions) === JSON.stringify(['b', 'c', 'd']));
// ---- take theirs with an input the form has ----------------------------------------
// The server names every posted key that holds the user's value. Only an
// input the user changed counts, and only exactly one.
function withInputs(names) {
  const c = conflict('description');
  c.inputs = names;
  return c;
}
// (a) the changed input and an untouched twin with the same value
const changed = fake('description', 'mine', 'orig');
const twin = fake('description_copy', 'mine', 'mine');
fakeInputs = [twin, changed];
valCalls.length = 0;
s = run([R409(body([withInputs(['description', 'description_copy'])])), ROK], [['theirs']]);
check('twin: the re-post carries yoursHash', sent(s.posts[1]).fields.description === 'Ydescription');
check('twin: the changed input is chosen, and shows their value', valCalls.length === 1 && valCalls[0][0] === 'description' && valCalls[0][1] === 'theirs');
check('twin: the untouched twin keeps its value', twin.value === 'mine');
check('twin: the baseline becomes theirsHash after success', s.base.fields.description === 'Tdescription');
valCalls.length = 0;
changed.value = 'mine';
s = run([R409(body([withInputs(['description', 'description_copy'])])), ROK], [['mine']]);
check('keep mine, input found: no input is touched', valCalls.length === 0 && s.base.fields.description === 'Tdescription');
// (b) two changed inputs both match: none is chosen, the baseline stays
fakeInputs = [fake('description', 'mine', 'orig'), fake('description_copy', 'mine', 'other')];
valCalls.length = 0;
s = run([R409(body([withInputs(['description', 'description_copy'])])), ROK], [['theirs']]);
check('two changed matches: no input is set', valCalls.length === 0);
check('two changed matches: the baseline stays yoursHash', s.base.fields.description === 'Ydescription');
// (c) the only match is untouched
fakeInputs = [fake('description', 'mine', 'mine')];
valCalls.length = 0;
s = run([R409(body([withInputs(['description'])])), ROK], [['theirs']]);
check('the only match is untouched: no input is set', valCalls.length === 0);
check('the only match is untouched: the baseline stays yoursHash', s.base.fields.description === 'Ydescription');
// a name the server did not list is never chosen
fakeInputs = [fake('other', 'mine', 'orig')];
valCalls.length = 0;
s = run([R409(body([withInputs(['description'])])), ROK], [['theirs']]);
check('a changed input the server did not name is not chosen', valCalls.length === 0 && s.base.fields.description === 'Ydescription');
// a secret never sets an input
fakeInputs = [fake('description', 'mine', 'orig')];
valCalls.length = 0;
const secretIn = withInputs(['description']);
secretIn.secret = true;
s = run([R409(body([secretIn])), ROK], [['theirs']]);
check('take theirs on a secret: no input is set, the baseline stays yoursHash', valCalls.length === 0 && s.base.fields.description === 'Ydescription');
fakeInputs = [];

s = run([R409(body([listConflict()])), ROK], [['theirs']]);
check('list: no scalar field moved', sent(s.posts[1]).fields.description === 'h0');

// ---- a field the re-post reports it wrote keeps that hash ------------------
// (a second round chose Keep mine for it): Take theirs must not move it.
fakeInputs = [fake('description', 'mine', 'orig')];
valCalls.length = 0;
s = run([R409(body([withInputs(['description'])])), { status: 200, data: { base: { fields: { description: 'W' } } } }], [['theirs']]);
check('written: a field the response wrote keeps the written hash', s.base.fields.description === 'W');
check('written: and its input is not touched', valCalls.length === 0);
fakeInputs = [];

// ---- an input that cannot hold their value keeps the safe fallback ---------
// A select without their option (a deleted image) holds nothing.
const noOpt = fake('description', 'mine', 'orig');
noOpt.accept = function(v) { return v === 'theirs' ? null : v; };
fakeInputs = [noOpt];
s = run([R409(body([withInputs(['description'])])), ROK], [['theirs']]);
check('their value does not fit: the input gets the user\'s value back', noOpt.value === 'mine');
check('their value does not fit: the baseline stays yoursHash', s.base.fields.description === 'Ydescription');
// A one-line input drops a newline.
const oneLine = fake('description', 'mine', 'orig');
oneLine.accept = function(v) { return String(v).replace(/\n/g, ''); };
fakeInputs = [oneLine];
const nl = withInputs(['description']);
nl.theirs = 'line1\nline2';
s = run([R409(body([nl])), ROK], [['theirs']]);
check('a newline the input drops: the input gets the user\'s value back', oneLine.value === 'mine');
check('a newline the input drops: the baseline stays yoursHash', s.base.fields.description === 'Ydescription');
fakeInputs = [];

// ---- a checkbox shows their value by its checked state ---------------------
const box = noAttr({ name: 'pending', type: 'checkbox', tagName: 'INPUT', value: 'on', checked: true, defaultChecked: false });
fakeInputs = [box];
const boxConflict = withInputs(['pending']);
boxConflict.theirs = '0';
s = run([R409(body([boxConflict])), ROK], [['theirs']]);
check('checkbox: take theirs unchecks it to their 0', box.checked === false);
check('checkbox: its value attribute is left alone', box.value === 'on');
check('checkbox: the baseline becomes theirsHash', s.base.fields.description === 'Tdescription');
// A boolean pair: they ticked it (1) and this user left it unticked (0). The
// box loaded ticked and this user unticked it, so it counts as changed.
box.defaultChecked = true;
box.checked = false;
boxConflict.theirs = '1';
boxConflict.yours = '0';
s = run([R409(body([boxConflict])), ROK], [['theirs']]);
check('checkbox, boolean pair theirs 1 / yours 0: take theirs ticks it', box.checked === true);
// A checkbox declared on a TEXT column (User returnlocal is declared
// authsource): theirs is a value, not a tick. Ticking it would clear the
// column on the next Update, so it stays unticked for every other pair.
for (const pair of [['oidc', ''], ['1', ''], ['1', '1'], ['oidc', '0'], ['0', '0']]) {
  box.checked = false;
  boxConflict.theirs = pair[0];
  boxConflict.yours = pair[1];
  s = run([R409(body([boxConflict])), ROK], [['theirs']]);
  check('checkbox on a text column, theirs "' + pair[0] + '" / yours "' + pair[1] + '": take theirs leaves it unticked', box.checked === false);
}
// A box this user ticked un-ticks for a non-boolean pair too.
box.defaultChecked = false;
box.checked = true;
boxConflict.theirs = '1';
boxConflict.yours = '';
s = run([R409(body([boxConflict])), ROK], [['theirs']]);
check('checkbox on a text column, theirs "1" / yours "": a ticked box is un-ticked', box.checked === false);
fakeInputs = [];

// ---- what counts as changed -----------------------------------------------
function sel(index, defaults, multiple) {
  const options = defaults.map(function(d, i) {
    return { selected: i === index, defaultSelected: d };
  });
  return { tagName: 'SELECT', multiple: !!multiple, selectedIndex: index, options: options };
}
check('select with no option marked selected, still on the first: unchanged', fogEditConflictChanged(sel(0, [false, false, false])) === false);
check('select with no option marked selected, moved off the first: changed', fogEditConflictChanged(sel(2, [false, false, false])) === true);
check('select with a marked option, still on it: unchanged', fogEditConflictChanged(sel(1, [false, true, false])) === false);
check('select with a marked option, moved: changed', fogEditConflictChanged(sel(2, [false, true, false])) === true);
check('checkbox ticked since load: changed', fogEditConflictChanged({ type: 'checkbox', checked: true, defaultChecked: false }) === true);
check('checkbox as loaded: unchanged', fogEditConflictChanged({ type: 'checkbox', checked: true, defaultChecked: true }) === false);

// ---- labels fill each placeholder once, as typed ---------------------------
check('format: %1$s and %2$s', fogEditConflictFormat('Changed by %1$s at %2$s', 'ann', 'noon') === 'Changed by ann at noon');
check('format: %s', fogEditConflictFormat('Changed by %s', 'ann') === 'Changed by ann');
check('format: a name holding $& and %2$s stays as typed', fogEditConflictFormat('Changed by %1$s at %2$s', 'x$&%2$s', 'noon') === 'Changed by x$&%2$s at noon');

process.exit(failures ? 1 : 0);
NODEEOF
[ $? -eq 0 ] || fail=1

[ "$fail" -eq 0 ] && echo "all edit conflict resolve checks passed"
exit "$fail"
