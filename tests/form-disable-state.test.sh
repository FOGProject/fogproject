#!/bin/bash
#
# A form lock must give every input back the state it had (#2769, #2770).
#
# $.fn.setContainerDisable(true) records each element's disabled state, and
# setContainerDisable(false) restores it. Before, unlock set everything to
# enabled, so the Printer edit form's hidden type sections (disabled by
# the type rule) came back enabled after the first save, and the second save
# posted every copy of port/ip/inf. fogEditConflictSettable reads the recorded
# state,
# so a field that was enabled before the save is settable while the form is
# locked for it.
#
# This EXECUTES the real code from fog.common.js on a real DOM (jsdom) with
# the real jQuery: $.fn.setContainerDisable, $.fn.initPrinterFormUI
# and fogEditConflictSettable, plus fog.conditional.fields.js, which disables
# the hidden sections. The Printer markup copies the shape that
# PrinterManagement emits: .printer-type-section blocks, d-none, the show and
# enable rules, one port input per section.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node or jsdom missing the test FAILS if CI is set, and
# prints SKIP otherwise.
#
# Usage: bash tests/form-disable-state.test.sh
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

const dom = new jsdom.JSDOM('<!doctype html><body></body>', {
  runScripts: 'outside-only'
});
const win = dom.window;
win.eval(fs.readFileSync(process.argv[3], 'utf8'));
win.eval(liftAssign('$.fn.setContainerDisable = function')
  + liftAssign('$.fn.initPrinterFormUI = function')
  + liftFunction('fogEditConflictSettable')
  + '\nwindow.__settable = fogEditConflictSettable;');
const conditional = fs.readFileSync(path.join(process.env.FOG_TEST_ROOT,
  'packages/web/management/js/fog/fog.conditional.fields.js'), 'utf8');
win.eval(conditional);
const $ = win.$;
// The attributes FOGPageRender::fieldWhen() writes on a printer type section.
function typeRule(type) {
  const rule = '\'{"printertype":["' + type + '"]}\'';
  return ' data-show-when=' + rule + ' data-enable-when=' + rule;
}

let failures = 0;
function check(name, cond) {
  if (cond) {
    console.log('ok  ' + name);
  } else {
    console.log('FAIL: ' + name);
    failures++;
  }
}
function form(html) {
  win.document.body.innerHTML = '<form id="f">' + html + '</form>';
  return $('#f');
}
function el(id) {
  return win.document.getElementById(id);
}

// 1. One input already disabled: lock, unlock, it stays disabled.
let f = form('<input id="a" name="a"><input id="b" name="b" disabled>'
  + '<select id="s"><option>x</option></select><textarea id="t"></textarea>'
  + '<button id="k" type="button">k</button>');
f.setContainerDisable(true);
check('lock disables every element',
  ['a', 'b', 's', 't', 'k'].every(function(id) { return el(id).disabled; }));
f.setContainerDisable(false);
check('unlock keeps the input that was disabled before the lock disabled',
  el('b').disabled === true);
check('unlock enables the inputs that were enabled before the lock',
  ['a', 's', 't', 'k'].every(function(id) { return !el(id).disabled; }));

// 2. The Printer shape: the type rule disables the hidden sections.
const section = function(type) {
  const name = type.toLowerCase();
  return '<div class="printer-type-section ' + name + ' d-none"'
    + typeRule(type) + '>'
    + '<input id="port-' + name + '" name="port" class="printerport-input"'
    + ' value="' + name + '"></div>';
};
f = form('<input id="name" name="name">'
  + '<select name="printertype" id="printertype">'
  + '<option value="Network">Network</option>'
  + '<option value="Local">Local</option></select>'
  + section('Network') + section('Local'));
f.initPrinterFormUI();
win.FogConditionalFields.apply();
check('printer: the visible section is enabled and the hidden one disabled',
  !el('port-network').disabled && el('port-local').disabled);
f.setContainerDisable(true);
f.setContainerDisable(false);
check('printer: after lock and unlock the visible section is enabled',
  !el('port-network').disabled && !el('name').disabled);
check('printer: after lock and unlock the hidden section stays disabled',
  el('port-local').disabled === true);
// The second save: the FormData holds only the visible copy of port.
f.setContainerDisable(true);
f.setContainerDisable(false);
const posted = new win.FormData(f[0]).getAll('port');
check('printer: a second save posts only the visible port',
  posted.length === 1 && posted[0] === 'network');

// 3. Overlapping locks: only the first records, only the last restores.
f = form('<input id="a" name="a"><input id="b" name="b" disabled>');
f.setContainerDisable(true);
f.setContainerDisable(true);
f.setContainerDisable(false);
check('nested lock: the first unlock leaves both inputs disabled',
  el('a').disabled === true && el('b').disabled === true);
f.setContainerDisable(false);
check('nested lock: the last unlock restores the enabled input',
  el('a').disabled === false);
check('nested lock: the last unlock restores the disabled input',
  el('b').disabled === true);
check('the last unlock clears both keys',
  ['a', 'b'].every(function(id) {
    return $('#' + id).data('fogPriorDisabled') === undefined
      && $('#' + id).data('fogLockDepth') === undefined;
  }));

// 4. Unlock with no lock behind it enables, as before.
f = form('<input id="a" name="a" disabled>');
f.setContainerDisable(false);
check('unlock with no record still enables', el('a').disabled === false);

// 5. #2770: with the form locked, settable follows the state before the lock.
f = form('<input id="a" name="a" type="text"><input id="b" name="b"'
  + ' type="text" disabled><input id="p" type="password">');
f.setContainerDisable(true);
check('locked form: a previously enabled text input is settable',
  win.__settable($('#a')) === true);
check('locked form: a previously disabled input is not settable',
  win.__settable($('#b')) === false);
check('locked form: a password input is still not settable',
  win.__settable($('#p')) === false);
f.setContainerDisable(false);
check('unlocked form: enabled is settable, disabled is not',
  win.__settable($('#a')) === true && win.__settable($('#b')) === false);

// 6. The real caller. The whole fog.common.js runs in its own jsdom with the
// real jQuery: $.fn.processForm, $.apiCall, the edit baseline prefilter, the
// 409 handler, the conflict modal and the modal safety net. Only the wire is
// stubbed (an ajax transport) and Bootstrap's modal (show and hide fire the
// events). The page is Printer-shaped: Network is shown, Local is hidden and
// disabled by the type rule, and both hold a "port". The 409 body is the shape
// FOGController::_editConflictEntry builds. The visible port declares
// data-fog-field so the conflict finds it.
function bootPage() {
  const d = new jsdom.JSDOM('<!doctype html><body></body>', {
    runScripts: 'outside-only',
    url: 'http://localhost/fog/management/index.php?node=printer&sub=edit&id=1'
  });
  const w = d.window;
  w.eval(fs.readFileSync(process.argv[3], 'utf8'));
  w.Pace = {track: function(fn) { fn(); }};
  w.eval(src);
  w.eval(conditional);
  const j = w.$;
  j.notifyFromAPI = function() {};
  j.fn.modal = function(act) {
    const m = this;
    if (act === 'show') {
      m.addClass('show').trigger('show.bs.modal').trigger('shown.bs.modal');
    } else if (act === 'hide') {
      m.removeClass('show').trigger('hidden.bs.modal');
    }
    return m;
  };
  w.document.body.innerHTML = '<script id="fog-edit-base" type="application/json"'
    + ' data-node="printer" data-id="1">'
    + JSON.stringify({fields: {port: 'h0'}, lists: {}, keyId: 'k',
      at: '2026-01-01 00:00:00'}) + '</script>'
    + '<form id="f" method="post" action="../management/index.php?node=printer'
    + '&sub=edit&id=1&tab=printer-general">'
    + '<input id="name" name="name" value="p1">'
    + '<select name="printertype" id="printertype">'
    + '<option value="Network">Network</option>'
    + '<option value="Local">Local</option></select>'
    + '<div class="printer-type-section network d-none"' + typeRule('Network') + '>'
    + '<label for="port-network">Printer Port</label>'
    + '<input id="port-network" name="port" class="printerport-input"'
    + ' data-fog-field="port" value="9100"></div>'
    + '<div class="printer-type-section local d-none"' + typeRule('Local') + '>'
    + '<input id="port-local" name="port" class="printerport-input"'
    + ' value="LPT1"></div></form>';
  const form = j('#f');
  form.initPrinterFormUI();
  w.FogConditionalFields.apply();
  return {w: w, $: j, form: form};
}
function realCaller(answers) {
  const p = bootPage();
  const posts = [];
  p.$.ajaxTransport('+*', function(opts) {
    return {
      send: function(headers, complete) {
        posts.push(opts.data);
        const a = answers.shift();
        complete(a.status, a.status === 200 ? 'OK' : 'Conflict',
          {text: JSON.stringify(a.body)}, 'Content-Type: application/json');
      },
      abort: function() {}
    };
  });
  p.posts = posts;
  p.$('#port-network').val('mine');
  p.save = function() {
    p.done = [];
    p.form.processForm(function(err) { p.done.push(err ? 'err' : 'ok'); });
  };
  return p;
}
const body409 = {
  error: 'Another user changed it.', title: 'Fail', labels: {stale: 'cannot change'},
  conflicts: [{field: 'port', yours: 'mine', theirs: 'theirs',
    yoursHash: 'Yp', theirsHash: 'Tp', baseHash: 'Bp'}]
};
const ok200 = {status: 200, body: {msg: 'ok', base: {fields: {}}}};
const portsPosted = function(p) {
  return new p.w.FormData(p.form[0]).getAll('port');
};
const hiddenOff = function(p) {
  return p.w.document.getElementById('port-local').disabled === true;
};

// Take theirs: the 409, the modal, the retry answering 200.
let rc = realCaller([{status: 409, body: body409}, ok200]);
rc.save();
const note = rc.$('#edit-conflict-modal .edit-conflict-stale');
check('real caller: the 409 opened the conflict modal with its row',
  rc.$('#edit-conflict-modal').length === 1
  && rc.$('#edit-conflict-modal tbody tr').length === 1);
// The modal adds the note only for a field it judges not settable.
check('real caller: no "cannot change" note on the visible field (#2770)',
  note.length === 0);
check('real caller: the modal is open and the form is still locked',
  rc.posts.length === 1 && rc.$('#name').prop('disabled') === true);
rc.$('#edit-conflict-modal input[value="theirs"]').prop('checked', true)
  .trigger('change');
rc.$('#edit-conflict-apply').trigger('click');
check('real caller: Take theirs re-posted and the save finished ok',
  rc.posts.length === 2 && rc.done.join() === 'ok');
check('real caller: Take theirs put their value in the visible field',
  rc.$('#port-network').val() === 'theirs');
check('real caller: after Take theirs the hidden section is still disabled',
  hiddenOff(rc));
check('real caller: after Take theirs the visible fields are enabled',
  !rc.$('#port-network').prop('disabled') && !rc.$('#name').prop('disabled'));

// Cancel: the modal hides with no choice, the caller's handler unlocks.
rc = realCaller([{status: 409, body: body409}]);
rc.save();
rc.$('#edit-conflict-cancel').trigger('click');
check('real caller: Cancel gave up with an error and posted once',
  rc.posts.length === 1 && rc.done.join() === 'err');
check('real caller: after Cancel the hidden section is still disabled (#2769)',
  hiddenOff(rc));
check('real caller: after Cancel the visible fields are enabled',
  !rc.$('#port-network').prop('disabled') && !rc.$('#name').prop('disabled'));
check('real caller: a save after Cancel posts one port',
  portsPosted(rc).length === 1 && portsPosted(rc)[0] === 'mine');

// The safety net keeps its purpose for an element no lock manages: a button
// a page disabled just before it opened a modal is enabled again on hide.
rc = bootPage();
rc.w.document.body.insertAdjacentHTML('beforeend',
  '<button id="opener">open</button>'
  + '<div class="modal" id="m"><div class="modal-body"></div></div>');
rc.$('#m').on('show.bs.modal', function() {
  rc.$('#opener').prop('disabled', true);
});
rc.$('#m').modal('show');
rc.$('#m').modal('hide');
check('safety net: an opener disabled by the open is enabled on hide',
  rc.$('#opener').prop('disabled') === false);

console.log(failures ? 'FAILED: ' + failures + ' check(s)' : 'all checks passed');
process.exit(failures ? 1 : 0);
NODEEOF
exit $?
