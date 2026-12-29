#!/bin/bash
#
# After a delete, the page's selection buttons stay off (#3529).
#
# The dialog closes after a confirmed delete. That close must not reach the
# page as a failed delete, and the modal safety net must not turn the buttons
# on again. After a cancel or a refusal the rows are still selected, so the
# buttons come back.
#
# This EXECUTES the real code from fog.common.js on a real DOM (jsdom) with
# the real jQuery: $.deleteSelected, $.confirmDelete, the modal helpers and
# the re-enable safety net. Only the Bootstrap plugin, the request and the
# table are stand-ins.
#
# jsdom is found as tests/form-disable-state.test.sh finds it. With node or
# jsdom missing the test FAILS if CI is set, and prints SKIP otherwise.
#
# Usage: bash tests/delete-selected-buttons.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
JS="$ROOT/packages/web/management/js/fog/fog.common.js"
JQ="$ROOT/packages/web/management/js/jquery.min.js"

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

const src = fs.readFileSync(process.argv[2], 'utf8');
// Lift a top-level statement from its first line to the first "\n};" or, for
// a function declaration, its matching brace.
function liftAssign(head) {
  const start = src.indexOf('\n' + head);
  if (start < 0) {
    console.log('FAIL: ' + head + ' was not found in fog.common.js');
    process.exit(1);
  }
  const end = src.indexOf('\n};', start);
  return src.slice(start + 1, end + 3);
}
function liftFunction(name) {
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

const netStart = src.indexOf("\n(function() {\n  var CANDIDATES = ");
if (netStart < 0) {
  console.log('FAIL: the re-enable safety net was not found in fog.common.js');
  process.exit(1);
}
const net = src.slice(netStart, src.indexOf('\n}());', netStart) + 6);

const dom = new jsdom.JSDOM('<!doctype html><body></body>', {
  runScripts: 'outside-only'
});
const win = dom.window;
// The page gets a clock that only wait() moves, so a busy computer cannot
// change the order of the steps.
let now = 0, lastTimer = 0;
const timers = new Map();
win.setTimeout = function(run, delay) {
  timers.set(++lastTimer, {run: run, at: now + (delay || 0)});
  return lastTimer;
};
win.clearTimeout = function(id) { timers.delete(id); };
win.eval(fs.readFileSync(process.argv[3], 'utf8'));
win.eval('var deleteConfirmModal, deleteConfirmButton, deleteLang,'
  + ' Common = {node: "thing"}, Pace = {track: function(f) { f(); }};\n'
  + ['$.fogDefaults', '$.deleteSelected', '$.confirmDelete', '$.finishConfirmDelete',
    '$.hideModal', '$.fn.registerModal', '$.fn.setContainerDisable'].map(function(n) {
    return liftAssign(n + ' = function');
  }).join('\n') + net);
const $ = win.$;
// Bootstrap's four events, in its order. It hides after a fade.
$.fn.modal = function(action) {
  const $m = this;
  if (action === 'show') {
    $m.trigger('show.bs.modal').trigger('shown.bs.modal');
  } else if (action === 'hide') {
    $m.trigger('hide.bs.modal');
    win.setTimeout(function() { $m.trigger('hidden.bs.modal'); }, 5);
  }
  return this;
};
$.notifyFromAPI = function() {};

let failures = 0;
function check(name, cond) {
  if (cond) {
    console.log('ok  ' + name);
  } else {
    console.log('FAIL: ' + name);
    failures++;
  }
}
// Runs every timer of the next 30 ms, in order of time. After each one the
// promises and the observers of the page get their turn.
const wait = async function() {
  const end = now + 30;
  for (;;) {
    await new Promise(setImmediate);
    const next = [...timers].filter(function(t) { return t[1].at <= end; })
      .sort(function(a, b) { return a[1].at - b[1].at || a[0] - b[0]; })[0];
    if (!next) { break; }
    timers.delete(next[0]);
    now = next[1].at;
    next[1].run.call(win);
  }
  now = end;
};

// A page as fog.host.list.js writes it: the click turns the button off, and a
// callback with an error turns it on again.
async function run(act, answer) {
  win.document.body.innerHTML = '<button id="remove">Remove selected</button>'
    + '<div class="modal" id="m"><button id="ok">Delete {0} {node}</button></div>';
  const calls = [];
  const table = {
    draw: function() {},
    rows: function() {
      return {ids: function() { return {toArray: function() { return ['7']; }}; }};
    }
  };
  $.ajax = function(url, o) { win.setTimeout(function() { answer(o); }, 1); };
  $('#remove').on('click', function() {
    $('#remove').prop('disabled', true);
    $.deleteSelected(table, function(err) {
      calls.push(err ? 'error' : 'done');
      if (err) {
        $('#remove').prop('disabled', false);
      }
    }, {modal: '#m', confirmSel: '#ok', url: 'x'});
  });
  win.document.getElementById('remove').click();
  await wait();
  act();
  await wait();
  return {calls: calls.join(','), off: $('#remove').prop('disabled')};
}
const confirm = function() { win.document.getElementById('ok').click(); };

(async function() {
  let r = await run(confirm, function(o) { o.success({}); });
  check('after a delete the button stays off', r.off === true);
  check('and the page is told once, that it is done', r.calls === 'done');
  r = await run(confirm, function(o) { o.error({status: 403, responseJSON: {}}); });
  check('after a refusal the button is on again', r.off === false);
  check('and the page is told once, that it failed', r.calls === 'error');
  r = await run(function() { $('#m').modal('hide'); }, function() {});
  check('after a cancel the button is on again', r.off === false);
  check('and the page is told that nothing was deleted', r.calls === 'error');
  const closeEarly = function(done) {
    return function(o) {
      $('#m').modal('hide');
      win.setTimeout(function() { done(o); }, 15);
    };
  };
  r = await run(confirm, closeEarly(function(o) { o.success({}); }));
  check('closed while the delete runs: the button stays off', r.off === true && r.calls === 'done');
  r = await run(confirm, closeEarly(function(o) { o.error({status: 403, responseJSON: {}}); }));
  check('closed while a refused delete runs: the button is on again', r.off === false && r.calls === 'error');
  process.exit(failures ? 1 : 0);
}());
NODEEOF
