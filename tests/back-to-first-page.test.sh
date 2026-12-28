#!/bin/bash
#
# Back to the first page of a browser tab loads that page again (#4117).
#
#   tests/back-to-first-page.test.sh
#
# The first page has no history state, and window.onpopstate ignored each entry
# without one: the address changed and the old content stayed.
#
# window.onpopstate is lifted out of fog.common.js verbatim.
#
# Needs node. Skips rather than failing when it is absent, the same as the
# other node-driven tests here.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
COMMON="$HERE/../packages/web/management/js/fog/fog.common.js"

[[ -f $COMMON ]] || { echo "ERROR: $COMMON not found" >&2; exit 1; }

command -v node >/dev/null 2>&1 || {
    echo "SKIP: node is not installed"
    exit 0
}

COMMON="$COMMON" node <<'NODEEOF'
const source = require('fs').readFileSync(process.env.COMMON, 'utf8')
  .match(/^  window\.onpopstate = function\(event\)\{[\s\S]*?\n  \};/m);
if (!source) {
  console.log('FAIL: window.onpopstate not found in fog.common.js');
  process.exit(1);
}

const page = 'https://fog.example/fog/management/index.php';
const links = ['?node=home', '?node=host&sub=list'].map((q) => ({
  attr: '../management/index.php' + q,
  href: page + q,
}));
// The two uses of jQuery: a selector on the literal href, and filter().
function $(selector) {
  const literal = selector.match(/\[href='(.*)'\]$/);
  const found = literal ? links.filter((l) => l.attr === literal[1]) : links.slice();
  found.filter = (fn) => Array.prototype.filter.call(found, (l) => fn.call(l));
  return found;
}

let failed = 0;
// `shown` is the page on the screen when the address changes.
function back(what, address, state, want, shown = '?node=image') {
  const window = {location: new URL(address)};
  const loads = [];
  const doPageLoad = (target, element, push) => loads.push(
    [target, element.map((l) => l.href), push]
  );
  const pageAddress = () => window.location.pathname + window.location.search;
  new Function('window', '$', 'doPageLoad', 'pageAddress', 'shownPage',
    'var ajaxPageLoading = false, addressMoved = false;' + source[0]
  )(window, $, doPageLoad, pageAddress, new URL(page + shown).pathname + new URL(page + shown).search);
  window.onpopstate({state: state});
  const ok = JSON.stringify(loads) === JSON.stringify(want);
  failed += ok ? 0 : 1;
  console.log((ok ? 'ok: ' : 'FAIL: ') + what + (ok ? '' : ' ' + JSON.stringify(loads)));
}

back(
  'the first page loads, and its menu entry is marked',
  page + '?node=home', null,
  [['/fog/management/index.php?node=home', [page + '?node=home'], false]]
);
back(
  'a first page that is not in the menu loads too',
  page + '?node=host&sub=edit&id=5', null,
  [['/fog/management/index.php?node=host&sub=edit&id=5', [], false]]
);
back(
  'a page from a menu link loads as before',
  page + '?node=host&sub=list', {target: links[1].attr},
  [[links[1].attr, [links[1].href], false]]
);
back('an anchor loads nothing', page + '?node=home#tab', null, [], '?node=home');
back('an empty anchor loads nothing', page + '?node=home#', null, [], '?node=home');
process.exit(failed ? 1 : 0);
NODEEOF
