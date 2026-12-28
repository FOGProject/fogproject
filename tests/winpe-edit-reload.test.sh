#!/bin/bash
#
# The WinPE edit page stays open after an Update that replaced a file, and
# shows the new size and hash (#3841).
#
# The server draws the "Stored: N bytes, SHA-256 ..." line under each file
# input, so a save that replaces a file makes the drawn line wrong. A reload
# would drop the toast of the save. The answer of the save holds the new
# lines, and fog.winpe.edit.js puts each one under its input. A save with no
# file has no lines in its answer and changes none.
#
# This EXECUTES the real fog.winpe.edit.js on a jsdom DOM with the real
# jQuery. $.registerGeneralTab is stubbed to capture the options the page
# passes, then onSuccess is called as registerGeneralTab calls it after a
# successful save. jsdom cannot navigate, so a reload shows up as its
# "Not implemented: navigation" error on the virtual console.
# tests/winpe-edit-page-db.test.php holds the server side of the answer.
#
# jsdom is found as tests/form-disable-state.test.sh finds it. With node or
# jsdom missing the test FAILS if CI is set, and prints SKIP otherwise.
#
# Usage: bash tests/winpe-edit-reload.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
JS="$ROOT/packages/web/management/js/fog/winpe/fog.winpe.edit.js"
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
[ -f "$JS" ] || { echo "FAIL: fog.winpe.edit.js not found at $JS"; exit 1; }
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

let failures = 0;
function check(name, cond) {
  if (cond) {
    console.log('ok  ' + name);
  } else {
    console.log('FAIL: ' + name);
    failures++;
  }
}

const KEYS = ['bcd', 'sdi', 'wim'];

// The help line of a file, as WinpeManagement::_fileHelp() draws it.
function line(key, text) {
  return '<p class="form-text" id="winpe-help-' + key + '">' + text + '</p>';
}

// One page load: the form the page renders, the real script, and the
// onSuccess it registered. `chosen` names the file inputs that hold a file,
// `data` is the answer of the save.
function run(chosen, data) {
  const vc = new jsdom.VirtualConsole();
  let navigated = false;
  vc.on('jsdomError', function(e) {
    if (/navigation/i.test(String(e && e.message))) {
      navigated = true;
    }
  });
  const dom = new jsdom.JSDOM(
    '<!doctype html><body><form id="winpe-general-form">'
    + '<input id="winpe" name="winpe" value="lab pe">'
    + KEYS.map(function(key) {
      return '<div><input type="file" name="' + key + '">' + line(key, 'old ' + key) + '</div>';
    }).join('')
    + '</form></body>',
    {runScripts: 'outside-only', url: 'https://fog.example/fog/management/index.php?node=winpe&sub=edit&id=1', virtualConsole: vc}
  );
  const win = dom.window;
  win.eval(fs.readFileSync(process.argv[3], 'utf8'));
  let opts = null;
  win.$.registerGeneralTab = function(o) {
    opts = o;
  };
  win.eval(fs.readFileSync(process.argv[2], 'utf8'));
  // A browser will not let a script set a file input's value; jsdom keeps the
  // same rule. Report a chosen file the way a browser does.
  const values = {};
  win.document.querySelectorAll('input[type="file"]').forEach(function(el) {
    values[el.name] = chosen.indexOf(el.name) >= 0 ? 'C:\\fakepath\\' + el.name : '';
    Object.defineProperty(el, 'value', {
      configurable: true,
      get: function() { return values[el.name]; },
      set: function(v) { values[el.name] = String(v); }
    });
  });
  if (opts && typeof opts.onSuccess === 'function') {
    opts.onSuccess(data);
  }
  // The text under each input, in the order of KEYS.
  const help = KEYS.map(function(key) {
    const lines = win.document.querySelectorAll('input[name="' + key + '"] ~ p.form-text');
    return lines.length === 1 ? lines[0].textContent : lines.length + ' lines';
  }).join('|');
  return {opts: opts, navigated: navigated, values: values, help: help, win: win};
}

const nameOnly = run([], {msg: 'WinPE boot media updated!'});
check('the page registers its General tab on #winpe-general-form',
  nameOnly.opts !== null && nameOnly.opts.formSel === '#winpe-general-form');
check('a save that replaced no file does not reload', nameOnly.navigated === false);
check('a save that replaced no file keeps the lines', nameOnly.help === 'old bcd|old sdi|old wim');

const answer = {msg: 'WinPE boot media updated!', fileHelp: {
  bcd: line('bcd', 'old bcd'),
  sdi: line('sdi', 'Stored: 5 bytes, SHA-256 abc.'),
  wim: line('wim', 'old wim')
}};
const oneFile = run(['sdi'], answer);
check('a save that replaced boot.sdi does not reload the page', oneFile.navigated === false);
check('the new line is under its input, and there is one line for each input',
  oneFile.help === 'old bcd|Stored: 5 bytes, SHA-256 abc.|old wim');
check('the file inputs are cleared after the save',
  oneFile.values.bcd === '' && oneFile.values.sdi === '' && oneFile.values.wim === '');
// The page stays open, so the next save must find the line again.
answer.fileHelp.sdi = line('sdi', 'Stored: 6 bytes, SHA-256 def.');
oneFile.opts.onSuccess(answer);
check('a second save shows its own line',
  oneFile.win.document.getElementById('winpe-help-sdi').textContent === 'Stored: 6 bytes, SHA-256 def.');

const allFiles = run(KEYS, answer);
check('a save that replaced all three files does not reload the page', allFiles.navigated === false);

if (failures) {
  console.log('FAIL (' + failures + ')');
  process.exit(1);
}
console.log('ok  all checks passed');
NODEEOF
