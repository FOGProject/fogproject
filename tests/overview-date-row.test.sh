#!/bin/bash
#
# The Overview chart's date row labels the right days, as local dates.
#
#   tests/overview-date-row.test.sh
#
# #2503 put a row of dates under the shared Overview stacked chart. The row's
# HTML comes from $.fogOverview.dateRowHtml(dates) in fog.overview.js: one
# cell per day, a label on the newest day and on every 5th day back from it,
# and '' for no days.
#
# The function and $.escapeHtml are lifted out of the source verbatim and
# called, so this checks what the function DOES and not what it contains.
#
# node runs under TZ=America/New_York. That zone is behind UTC, so parsing
# 'Y-m-d' with new Date('Y-m-d') reads it as UTC midnight and shows the day
# before. Under TZ=UTC both parses agree and that bug hides. LC_ALL pins the
# "Dec 7" format; de_DE would give "7. Dez.".
#
# Needs node. Skips rather than failing when it is absent, the same as the
# other node-driven tests here.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
WEB="$REPO/packages/web"
COMMON="$WEB/management/js/fog/fog.common.js"
OVERVIEW="$WEB/management/js/fog/fog.overview.js"

for f in "$COMMON" "$OVERVIEW"; do
    [[ -f $f ]] || { echo "ERROR: $f not found" >&2; exit 1; }
done

command -v node >/dev/null 2>&1 || {
    echo "SKIP: node is not installed"
    exit 0
}

PASS=0
FAIL=0

node_out=$(COMMON="$COMMON" OVERVIEW="$OVERVIEW" \
    TZ=America/New_York LC_ALL=en_US.UTF-8 node <<'NODEEOF'
const fs = require('fs');
const common = fs.readFileSync(process.env.COMMON, 'utf8');
const overview = fs.readFileSync(process.env.OVERVIEW, 'utf8');

// $.escapeHtml, verbatim.
const esc = common.match(/\$\.escapeHtml = (function\(str\) \{[\s\S]*?\n\})/);
if (!esc) {
  console.log('FAIL: $.escapeHtml could not be located in fog.common.js');
  process.exit(0);
}
// $.map, as jQuery runs it for an array: the callback gets (value, index).
const $ = {
  map: (arr, fn) => Array.prototype.map.call(arr, (v, i) => fn(v, i)),
};
// eslint-disable-next-line no-new-func
$.escapeHtml = new Function('return (' + esc[1] + ');')();

// $.fogOverview.dateRowHtml, verbatim: from its assignment to the closing
// brace at the same indent.
const row = overview.match(
  /\$\.fogOverview\.dateRowHtml = (function\(dates\) \{[\s\S]*?\n    \})/
);
if (!row) {
  console.log('FAIL: $.fogOverview.dateRowHtml could not be located in fog.overview.js');
  process.exit(0);
}
// eslint-disable-next-line no-new-func
const dateRowHtml = new Function('$', 'return (' + row[1] + ');')($);

// The text of each cell of the row, in order.
function cells(html) {
  const out = [];
  const re = /<div class="[^"]*"[^>]*>(.*?)<\/div>/g;
  const inner = html.replace(/^<div class="d-flex fog-chart-dates">/, '')
    .replace(/<\/div>$/, '');
  let m;
  while ((m = re.exec(inner))) {
    out.push(m[1].replace(/<[^>]+>/g, ''));
  }
  return out;
}

function report(ok, what) {
  console.log((ok ? 'PASS' : 'FAIL') + ': ' + what);
}

// 30 days, 2025-11-08 .. 2025-12-07, built as local dates.
const dates = [];
for (let d = new Date(2025, 10, 8); dates.length < 30; d.setDate(d.getDate() + 1)) {
  dates.push(d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0')
    + '-' + String(d.getDate()).padStart(2, '0'));
}
const html = dateRowHtml(dates);
const got = cells(html);
report(
  /^<div class="d-flex fog-chart-dates">/.test(html),
  'the row is a .fog-chart-dates flex row'
);
report(got.length === 30, '30 dates give 30 cells -> ' + got.length);
const labels = got.filter((c) => c !== '');
const want = ['Nov 12', 'Nov 17', 'Nov 22', 'Nov 27', 'Dec 2', 'Dec 7'];
report(
  JSON.stringify(labels) === JSON.stringify(want),
  'the newest day and every 5th day back are labeled -> ' + JSON.stringify(labels)
);
report(
  got.length === 30 && got.filter((c) => c === '').length === 24,
  'the other 24 cells are empty'
);
report(
  got[29] === 'Dec 7',
  '2025-12-07 shows as the local day, not the day before -> ' + got[29]
);
report(dateRowHtml([]) === '', 'no days give no row');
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
# A node crash prints no PASS or FAIL line at all. Six checks must pass,
# so a crash fails here rather than reading as "0 passed, 0 failed".
[[ $FAIL -eq 0 && $PASS -eq 6 ]] || exit 1
