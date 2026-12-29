#!/bin/bash
#
# The snapin list of a Remote FOG card (#3089): what it shows for a snapin
# that is not picked, one that is picked and unchanged, and one whose name or
# file changed on the remote server, and for which of them Pick snapin is on.
#
# This runs the whole page script with DataTables on the page's own HTML
# (tests/lib/remote-server-page.js). Only the wire is a double.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node, php or jsdom missing the test FAILS if CI is
# set, and prints SKIP otherwise.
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
command -v php >/dev/null 2>&1 || missing "php is not installed"

node - "$ROOT" <<'NODEEOF'
const root = process.argv[2];
const jsdom = require(root + '/tests/lib/find-jsdom.js')(root);
if (!jsdom) {
  console.log((process.env.CI ? 'FAIL' : 'SKIP') + ': jsdom was not found (set FOG_JSDOM_PATH, or npm install jsdom)');
  process.exit(process.env.CI ? 1 : 0);
}
const lib = require(root + '/tests/lib/remote-server-page.js');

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
const names = {1: 'New', 2: 'Same', 3: 'Name now', 4: 'File', 5: 'Broken', 6: 'Busy', 7: 'Hidden'};
const CHANGED = 'Changed on the remote server. Delete the local snapin to pick it again.';

(async function() {
  const html = lib.render(root, {all: ['*']}).all;
  const page = await lib.open(root, jsdom, html, [{id: 7}], {getRemoteSnapins: answer});
  await page.click(7, 'show-snapins');
  const rows = page.rows(7, 'snapins'), $ = page.$;
  const local = id => $(rows.find(tr => $(tr).children().first().text() === names[id])).children().eq(3);
  // Whether Pick snapin is on with only this snapin ticked.
  const offers = {};
  for (const id of Object.keys(names)) {
    await page.tick(7, 'snapins', names[id]);
    offers[id] = page.ticked(7, 'snapins').join() === names[id] && page.on(7, 'snapins').join() === 'pick-snapin';
    await page.tick(7, 'snapins', names[id]);
  }
  const checks = {
    'every snapin has one row of four cells': rows.length === 7 && rows.every(tr => tr.children.length === 4),
    'no row has a button': $(rows).find('button').length === 0,
    'with nothing ticked Pick snapin is off': page.on(7, 'snapins').length === 0,
    'a snapin that is not picked can be picked': local(1).text() === '' && offers[1],
    'an unchanged pick names the local snapin with a link': local(2).text() === 'Picked <b>Local 2</b>'
      && local(2).find('a').attr('href') === '../management/index.php?node=snapin&sub=edit&id=102',
    'an unchanged pick cannot be picked': !offers[2],
    'a changed name says so, and cannot be picked': local(3).text().indexOf(CHANGED) === 0 && !offers[3],
    'a changed file says so, and cannot be picked': local(4).text().indexOf(CHANGED) === 0 && !offers[4],
    'a pick with no name of its local snapin has no link': local(7).text() === 'Picked' && local(7).find('a').length === 0
      && !offers[7],
    'a failed pick shows its reason and can be picked again': local(5).text() === 'Failed: No <i>space</i>'
      && offers[5] && local(5).find('a').length === 0,
    'a running pick cannot be picked': local(6).text() === 'Downloading' && !offers[6],
    'names and reasons are text, not markup': page.box(7, 'snapins').find('tbody').find('b, i').length === 0,
    'no script error': page.errors.length === 0
  };
  const failed = Object.keys(checks).filter(name => !checks[name]);
  failed.forEach(name => console.log('FAIL: ' + name));
  if (failed.length) {
    process.exit(1);
  }
  console.log('ok  ' + Object.keys(checks).length + ' checks passed');
  process.exit(0);
})().catch(error => {
  console.log('FAIL: ' + (error && error.stack || error));
  process.exit(1);
});
NODEEOF
