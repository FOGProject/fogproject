#!/bin/bash
#
# Guards fogCsvFormulaSafe() in fog.common.js: the guard the grids' own Copy
# and CSV buttons run on every exported cell (#2354).
#
#   tests/client-export-formula-safe.test.sh
#
# A cell that starts with = + - @ tab or CR is run as a formula when the file
# is opened or the copy is pasted into a spreadsheet. Disk models, serials and
# host names are partly client-supplied, so the browser export needs the same
# guard as FOGPage::csvFormulaSafe() on the server. The two must agree; the
# cases below include the server test's cases (tests/report-export.test.php).
#
# The function is cut out of fog.common.js and run by node, so this checks
# the shipped code, not a copy of it. That the buttons call it is checked in a
# browser: driving DataTables Buttons here would need a DOM.
#
# Needs node. Skips (exit 0) when it is absent.
#
# Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
COMMON="$HERE/../packages/web/management/js/fog/fog.common.js"

[[ -f $COMMON ]] || { echo "ERROR: $COMMON not found" >&2; exit 1; }

command -v node >/dev/null 2>&1 || {
    echo "SKIP: node is not installed"
    exit 0
}

node - "$COMMON" <<'EOF'
const fs = require('fs');
const src = fs.readFileSync(process.argv[2], 'utf8');
const m = src.match(/function fogCsvFormulaSafe\(value\) \{[\s\S]*?\n\}\n/);
if (!m) {
    console.log('FAIL: fogCsvFormulaSafe() not found in fog.common.js');
    process.exit(1);
}
const fogCsvFormulaSafe = new Function(m[0] + '\nreturn fogCsvFormulaSafe;')();
const cases = [
    ['=HYPERLINK(1)', "'=HYPERLINK(1)"],
    ['+1', "'+1"],
    ['@x', "'@x"],
    ['\tcmd', "'\tcmd"],
    ['\rcmd', "'\rcmd"],
    ['-cmd', "'-cmd"],
    ['-1+1', "'-1+1"],
    ['-5', '-5'],
    ['-3.2', '-3.2'],
    ['-1e5', '-1e5'],
    ['-.5', '-.5'],
    ['-Infinity', "'-Infinity"],
    ['host-01', 'host-01'],
    ['', ''],
];
let fail = 0;
for (const [input, want] of cases) {
    const got = fogCsvFormulaSafe(input);
    if (got === want) {
        console.log('PASS: ' + JSON.stringify(input) + ' -> ' + JSON.stringify(got));
    } else {
        console.log('FAIL: ' + JSON.stringify(input) + ' gave ' + JSON.stringify(got)
            + ', want ' + JSON.stringify(want));
        fail++;
    }
}
if (fogCsvFormulaSafe(42) !== 42 || fogCsvFormulaSafe(null) !== null) {
    console.log('FAIL: a non-string cell must pass through unchanged');
    fail++;
} else {
    console.log('PASS: a non-string cell passes through unchanged');
}
process.exit(fail ? 1 : 0);
EOF
