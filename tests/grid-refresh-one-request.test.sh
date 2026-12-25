#!/bin/bash
#
# The toolbar's Refresh sends one request for each click (#3744).
#
#   tests/grid-refresh-one-request.test.sh
#
# On a server-side grid a draw is a request of its own, so
# clear().draw() followed by ajax.reload() asked the server twice. A grid
# that is not server-side still empties and then loads again.
#
# Each Refresh button's action is lifted out of the source verbatim and run
# against a stand-in DataTables API that counts requests, with fogRefreshGrid
# as fog.common.js defines it.
#
# Needs node. Skips rather than failing when it is absent, the same as the
# other node-driven tests here.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
JSDIR="$HERE/../packages/web/management/js/fog"
COMMON="$JSDIR/fog.common.js"
TOPOLOGY="$JSDIR/network/fog.network.nettopology.js"

for f in "$COMMON" "$TOPOLOGY"; do
    [[ -f $f ]] || { echo "ERROR: $f not found" >&2; exit 1; }
done

command -v node >/dev/null 2>&1 || {
    echo "SKIP: node is not installed"
    exit 0
}

COMMON="$COMMON" TOPOLOGY="$TOPOLOGY" node <<'NODEEOF'
const fs = require('fs');
const common = fs.readFileSync(process.env.COMMON, 'utf8');
const topology = fs.readFileSync(process.env.TOPOLOGY, 'utf8');

const helper = common.match(/^function fogRefreshGrid\(dt\) \{[\s\S]*?\n\}/m);
const button = /text: '<i class="fas fa-arrows-rotate"><\/i> Refresh',\s*action: (function\([^)]*\) \{[\s\S]*?\n\s*\})/g;
const actions = [];
for (const [name, src] of [['fog.common.js', common], ['nettopology', topology]]) {
  [...src.matchAll(button)].forEach((m, i) => {
    actions.push([name + ' #' + (i + 1), m[1]]);
  });
}

let failed = 0;
function check(ok, what) {
  if (!ok) {
    failed++;
  }
  console.log((ok ? 'ok: ' : 'FAIL: ') + what);
}

// Export, report and management toolbars, and network topology.
check(actions.length === 4, 'found 4 Refresh buttons, got ' + actions.length);

function grid(serverSide) {
  const log = [];
  const dt = {
    page: { info: () => ({ serverSide }) },
    clear: () => { log.push('clear'); return dt; },
    draw: () => { log.push(serverSide ? 'request' : 'draw'); return dt; },
    ajax: { reload: () => { log.push('request'); } },
  };
  return { dt, log };
}

for (const [name, src] of actions) {
  // eslint-disable-next-line no-new-func
  const action = new Function(
    (helper ? helper[0] : '') + '\nreturn (' + src + ');'
  )();
  const server = grid(true);
  action(null, server.dt);
  const sent = server.log.filter((e) => e === 'request').length;
  check(sent === 1, name + ': server-side grid sends 1 request, sent ' + sent);

  const client = grid(false);
  action(null, client.dt);
  const got = client.log.join(',');
  check(
    got === 'clear,draw,request',
    name + ': other grid empties then loads, did ' + got
  );
}

process.exit(failed ? 1 : 0);
NODEEOF
