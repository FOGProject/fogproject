#!/bin/bash
#
# The Unattended deploy warning on the image Boot PIN form (#2639).
#
#   tests/image-pin-unattended-warning.test.sh
#
# While the Unattended deploy box is ticked, the form shows an alert-warning
# that names when the PIN expires. The date is the expiry that
# fog.bootpin.lifetime.js computes from the lifetime fields. With empty
# fields it is now plus the server default (data-default-minutes). While the
# lifetime is an error it is the text with no date. Unticked, it is hidden.
# It is a warning only and never disables Request PIN.
#
# showUnattendedWarning() is lifted out of fog.image.edit.js verbatim and
# run against the REAL FogBootPinLifetime and a small stand-in for jQuery,
# so this checks what the function DOES, not what it contains.
#
# Needs node. Skips rather than failing when it is absent, the same as the
# other node-driven tests here.
#
# Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
WEB="$REPO/packages/web"
LIFETIME="$WEB/management/js/fog/fog.bootpin.lifetime.js"
EDIT="$WEB/management/js/fog/image/fog.image.edit.js"

for f in "$LIFETIME" "$EDIT"; do
    [[ -f $f ]] || { echo "ERROR: $f not found" >&2; exit 1; }
done

command -v node >/dev/null 2>&1 || {
    echo "SKIP: node is not installed"
    exit 0
}

# A fixed zone, so the formatted local dates below do not depend on the box.
node_out=$(TZ=UTC LIFETIME="$LIFETIME" EDIT="$EDIT" node <<'NODEEOF'
const fs = require('fs');
const Lifetime = require(process.env.LIFETIME);
const src = fs.readFileSync(process.env.EDIT, 'utf8');

// showUnattendedWarning(), cut out by brace matching.
const at = src.indexOf('function showUnattendedWarning(result) {');
if (at < 0) {
  console.log('FAIL: showUnattendedWarning() could not be located in fog.image.edit.js');
  process.exit(0);
}
let depth = 0;
let i = src.indexOf('{', at);
for (; i < src.length; i++) {
  if (src[i] === '{') depth++;
  if (src[i] === '}' && --depth === 0) break;
}
const fnSrc = src.slice(at, i + 1);

// The page state the function reads and writes.
const page = {checked: false, text: '', hidden: true, submitTouched: false};
const warnData = {
  defaultMinutes: 90,
  warning: 'Any computer that boots this PIN is erased and deployed with no '
    + 'confirmation, until %1$s. A longer lifetime gives more time to guess the PIN.',
  warningNoDate: 'Any computer that boots this PIN is erased and deployed with no '
    + 'confirmation, until the PIN expires. A longer lifetime gives more time to guess the PIN.'
};
function $(sel) {
  if (sel === '#image-boot-pin-unattended') {
    return {is: (q) => q === ':checked' && page.checked};
  }
  if (sel === '#image-boot-pin-unattended-warning') {
    const w = {
      data: (k) => warnData[k],
      text: (v) => { page.text = v; return w; },
      addClass: (c) => { if (c === 'd-none') page.hidden = true; return w; },
      removeClass: (c) => { if (c === 'd-none') page.hidden = false; return w; }
    };
    return w;
  }
  // Anything else, Request PIN included, is a selector it must not touch.
  page.submitTouched = true;
  return {};
}
// eslint-disable-next-line no-new-func
const show = new Function('$', 'FogBootPinLifetime', 'Date',
  'return (' + fnSrc + ');')($, Lifetime, Date);

const now = new Date(Date.UTC(2026, 11, 9, 12, 0, 0));
const max = 1440;
const out = [];
function check(name, ok) {
  out.push((ok ? 'PASS: ' : 'FAIL: ') + name);
}

// Unticked: hidden, empty.
page.checked = false;
show(Lifetime.lifetime(3, 'hours', null, now, max));
check('unticked: the warning is hidden and empty', page.hidden && page.text === '');

// Ticked, 3 hours: the expiry is the lifetime's.
page.checked = true;
show(Lifetime.lifetime(3, 'hours', null, now, max));
check(
  'ticked with 3 hours: shown, naming 2026-12-09 15:00',
  !page.hidden && page.text === warnData.warning.replace('%1$s', '2026-12-09 15:00')
);

// The lifetime changes: the date follows.
show(Lifetime.lifetime(1, 'days', null, now, max));
check(
  'the lifetime changed to 1 day: the date is 2026-12-10 12:00',
  !page.hidden && page.text === warnData.warning.replace('%1$s', '2026-12-10 12:00')
);

// The maximum lifetime is still a warning, not an error.
show(Lifetime.lifetime(1440, 'minutes', null, now, max));
check(
  'at the maximum lifetime: still the dated warning',
  !page.hidden && page.text.indexOf('2026-12-10 12:00') > 0
);

// Empty fields: now plus the default, 90 minutes. The real clock, so the
// check is the shape and the window.
const before = Date.now();
show(Lifetime.lifetime(null, 'minutes', null, now, max));
const m = /until (\d{4}-\d{2}-\d{2} \d{2}:\d{2})\./.exec(page.text);
const shown = m ? new Date(m[1].replace(' ', 'T') + ':00Z').getTime() : NaN;
check(
  'empty lifetime: the date is now plus the default 90 minutes',
  !page.hidden && m
    && shown >= Math.floor((before + 90 * 60000) / 60000) * 60000 - 60000
    && shown <= Date.now() + 90 * 60000
);

// A lifetime error: the warning with no date.
show(Lifetime.lifetime(2000, 'minutes', null, now, max));
check(
  'a lifetime error: the warning shows with no date',
  !page.hidden && page.text === warnData.warningNoDate
);

// Unticked again: hidden.
page.checked = false;
show(Lifetime.lifetime(3, 'hours', null, now, max));
check('unticked again: hidden and empty', page.hidden && page.text === '');

check('it never touched Request PIN or any other element', !page.submitTouched);

console.log(out.join('\n'));
NODEEOF
)

echo "$node_out"
if printf '%s\n' "$node_out" | grep '^FAIL' >/dev/null; then
    exit 1
fi
if ! printf '%s\n' "$node_out" | grep '^PASS' >/dev/null; then
    echo "FAIL: the node checks printed nothing"
    exit 1
fi
exit 0
