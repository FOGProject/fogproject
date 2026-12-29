#!/bin/bash
#
# The snapin list of a Remote FOG card (#3089): what it shows for a snapin
# that is not picked, one that is picked and unchanged, and one whose name or
# file changed on the remote server.
#
# This runs showSnapins() of the shipped script on a real DOM (jsdom) with the
# real jQuery. Only the request is a double.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node or jsdom missing the test FAILS if CI is set, and
# prints SKIP otherwise.
#
# Usage: bash tests/remote-snapin-list-js.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u

ROOT="$(cd "$(dirname "$0")/.." && pwd)"

missing() {
    if [ -n "${CI:-}" ]; then
        echo "FAIL: $1"
        exit 1
    fi
    echo "SKIP: $1"
    exit 0
}

command -v node >/dev/null 2>&1 || missing "node is not installed"

export FOG_TEST_ROOT="$ROOT"
node - "$ROOT/packages/web/management/js" <<'NODEEOF'
const fs = require('fs');
const path = require('path');
const os = require('os');
const cp = require('child_process');

function findJsdom() {
  const roots = [];
  if (process.env.FOG_JSDOM_PATH) {
    roots.push(process.env.FOG_JSDOM_PATH);
  }
  roots.push(process.env.FOG_TEST_ROOT);
  const npx = path.join(os.homedir(), '.npm', '_npx');
  try {
    fs.readdirSync(npx).forEach(d => roots.push(path.join(npx, d, 'node_modules')));
  } catch (e) { /* no npx cache */ }
  try {
    roots.push(cp.execSync('npm root -g', {stdio: ['ignore', 'pipe', 'ignore']}).toString().trim());
  } catch (e) { /* no npm */ }
  for (const r of roots) {
    try {
      return require(require.resolve('jsdom', {paths: [r]}));
    } catch (e) { /* try the next root */ }
  }
  return null;
}

const jsdom = findJsdom();
if (!jsdom) {
  console.log((process.env.CI ? 'FAIL' : 'SKIP') + ': jsdom was not found (set FOG_JSDOM_PATH, or npm install jsdom)');
  process.exit(process.env.CI ? 1 : 0);
}

const js = process.argv[2];
const source = fs.readFileSync(path.join(js, 'fog/remoteserver/fog.remoteserver.list.js'), 'utf8');
const start = source.indexOf('  function showSnapins(');
const end = source.indexOf('\n  }\n', start);
if (start < 0 || end < 0) {
  console.log('FAIL: showSnapins() was not found');
  process.exit(1);
}
const window = new jsdom.JSDOM('<!doctype html><div id="card"><div class="remoteserver-snapins"></div></div>',
  {runScripts: 'outside-only'}).window;
window.eval(fs.readFileSync(path.join(js, 'jquery.min.js'), 'utf8'));
const $ = window.$;

const entry = (id, name, sha512) => ({id, name, sha512, size: 1, transferable: true, hasArguments: false});
const pick = (id, name, hash, more) => Object.assign({
  rspSourceID: id, rspSourceName: name, rspHash: hash, rspLocalID: id + 100, sName: '<b>Local ' + id + '</b>',
  rspState: 'complete', rspMessage: ''
}, more);
const answer = {
  next: null, groups: [{id: 1, name: 'g'}],
  data: [entry(1, 'New', 'a'), entry(2, 'Same', 'b'), entry(3, 'Name now', 'c'), entry(4, 'File', 'now'),
    entry(5, 'Broken', 'e'), entry(6, 'Busy', 'f'), entry(7, 'Hidden', 'g')],
  picks: [pick(7, 'Hidden', 'g', {sName: ''}), pick(2, 'Same', 'b'), pick(3, 'Name then', 'c'), pick(4, 'File', 'then'),
    pick(5, 'Broken', 'then', {rspState: 'failed', rspLocalID: null, sName: null, rspMessage: 'No <i>space</i>'}),
    pick(6, 'Busy', 'f', {rspState: 'running', rspLocalID: null, sName: null})]
};
new window.Function('$', 't', 'get', 'size', 'snapinDialog', source.slice(start, end + 4) + '; return showSnapins;')(
  $, key => key, (sub, done) => done(null, answer), String, () => {}
)($('#card'), 0);

const cell = (id, column) => $('#card tbody tr').eq(id - 1).children().eq(column);
const local = id => cell(id, 3), button = id => cell(id, 4).find('button');
const checks = {
  'every snapin has one row of five cells': $('#card tbody tr').length === 7
    && $('#card tbody tr').get().every(tr => tr.children.length === 5),
  'a snapin that is not picked offers the button': local(1).text() === '' && button(1).length === 1 && !button(1).prop('disabled'),
  'an unchanged pick names the local snapin with a link': local(2).text() === 'snapin-pick-complete <b>Local 2</b>'
    && local(2).find('a').attr('href') === '../management/index.php?node=snapin&sub=edit&id=102',
  'an unchanged pick has no button': button(2).length === 0,
  'a changed name says so, with no button': local(3).text().indexOf('snapin-pick-changed') === 0 && button(3).length === 0,
  'a changed file says so, with no button': local(4).text().indexOf('snapin-pick-changed') === 0 && button(4).length === 0,
  'a pick with no name of its local snapin has no link': local(7).text() === 'snapin-pick-complete' && local(7).find('a').length === 0
    && button(7).length === 0,
  'a failed pick shows its reason and offers the button': local(5).text() === 'snapin-pick-failed: No <i>space</i>'
    && !button(5).prop('disabled') && local(5).find('a').length === 0,
  'a running pick has a disabled button': local(6).text() === 'snapin-pick-running' && button(6).prop('disabled'),
  'names and reasons are text, not markup': $('#card b, #card i').length === 0
};
const failed = Object.keys(checks).filter(name => !checks[name]);
failed.forEach(name => console.log('FAIL: ' + name));
if (failed.length) {
  process.exit(1);
}
console.log('ok  ' + Object.keys(checks).length + ' checks passed');
NODEEOF
