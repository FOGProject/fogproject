#!/bin/bash
#
# Guards the Boot PIN lifetime converter (#2638).
#
#   tests/boot-pin-lifetime-calculator.test.sh
#
# fog.bootpin.lifetime.js turns "3 hours", "1 month" or an exact "Expires at"
# into the minutes the server takes. The image Boot PIN tab and the multicast
# PIN modal both post what it returns, so a wrong answer here is a PIN that
# expires at a time nobody chose.
#
# It runs under TZ=America/New_York because the calendar units must use the
# LOCAL getters and setters. Two cases below are ones a UTC implementation
# gets wrong in that zone: 2026-01-30 20:00 local is already Jan 31 in UTC,
# so UTC math clamps to Feb 27; and 2026-03-01 12:00 EST + 1 month crosses
# the DST change, so UTC math lands on 13:00 EDT.
#
# The last checks are not about the JS itself: Page.php must serve the file on
# the image and task nodes, or both forms throw on FogBootPinLifetime.
#
# The converter checks need node and skip when it is absent, as
# apidocs-request-snippets.test.sh does. The Page.php checks run either way.
#
# Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/.." && pwd)"
WEB="$REPO/packages/web"
LIFETIME="$WEB/management/js/fog/fog.bootpin.lifetime.js"
PAGE="$WEB/src/Base/Page.php"

[[ -f $LIFETIME ]] || { echo "ERROR: $LIFETIME not found" >&2; exit 1; }

PASS=0
FAIL=0
ok()  { echo "PASS: $1"; PASS=$((PASS + 1)); }
bad() { echo "FAIL: $1"; FAIL=$((FAIL + 1)); }

# --- Page.php serves the file on both nodes, before the node's own file ----

block="$(awk "/'image' === \\\$node \\|\\| 'task' === \\\$node/,/}/" "$PAGE")"
if printf '%s\n' "$block" | grep -F "'js/fog/fog.bootpin.lifetime.js'" >/dev/null; then
    ok "Page.php serves fog.bootpin.lifetime.js on the image and task nodes"
else
    bad "Page.php does not serve fog.bootpin.lifetime.js on the image and task nodes"
fi
served="$(grep -n "fog.bootpin.lifetime.js'" "$PAGE" | awk -F: 'NR == 1 {print $1}')"
own="$(grep -n 'files\[\] = \$filepaths;' "$PAGE" | awk -F: 'NR == 1 {print $1}')"
if [[ -n $served && -n $own && $served -lt $own ]]; then
    ok "Page.php lists it before the node's own file"
else
    bad "Page.php lists it after the node's own file, or not at all"
fi

# The converter needs node; the Page.php checks above do not.
command -v node >/dev/null 2>&1 || {
    echo "SKIP: node is not installed"
    echo "$PASS passed, $FAIL failed"
    [[ $FAIL -eq 0 ]]; exit $?
}

# --- the converter, exercised directly -------------------------------------

TZ=America/New_York node - "$LIFETIME" <<'NODEEOF'
'use strict';

const L = require(process.argv[2]);

let failed = 0;
function check(name, cond, detail) {
    if (cond) {
        console.log('PASS: ' + name);
    } else {
        console.log('FAIL: ' + name + (detail ? '\n      ' + detail : ''));
        failed++;
    }
}
// A local wall-clock time, built with the local constructor.
function at(y, mo, d, h, mi) {
    return new Date(y, mo - 1, d, h, mi || 0, 0, 0);
}
function same(a, b) {
    return a instanceof Date && b instanceof Date && a.getTime() === b.getTime();
}

const BIG = 10000000;
const now = at(2026, 12, 9, 14, 5);

// The fixed units.
[
    ['minutes', 1], ['hours', 60], ['days', 1440], ['weeks', 10080]
].forEach(function ([unit, per]) {
    const r = L.lifetime(3, unit, null, now, BIG);
    check('3 ' + unit + ' is ' + (3 * per) + ' minutes',
        r.minutes === 3 * per && r.error === null
        && r.expires.getTime() === now.getTime() + 3 * per * 60000,
        JSON.stringify(r));
});
check('3 hours posts 180', L.lifetime(3, 'hours', null, now, 1440).minutes === 180);
check('1 week is 10080 with the maximum raised',
    L.lifetime(1, 'weeks', null, now, 10080).minutes === 10080
    && L.lifetime(1, 'weeks', null, now, 10080).error === null);
check('90 minutes is 90', L.lifetime(90, 'minutes', null, now, 1440).minutes === 90);

// Calendar months: 2026-12-09 + 1 month is 31 days, not a fixed 30.
let r = L.lifetime(1, 'months', null, now, BIG);
check('2026-12-09 + 1 month = 44640 minutes', r.minutes === 44640, JSON.stringify(r));
check('2026-12-09 14:05 + 1 month = 2027-01-09 14:05', same(r.expires, at(2027, 1, 9, 14, 5)));

// The clamp to the target month's last day, keeping the time of day.
r = L.lifetime(1, 'months', null, at(2026, 1, 31, 9, 30), BIG);
check('2026-01-31 + 1 month = 2026-02-28', same(r.expires, at(2026, 2, 28, 9, 30)), String(r.expires));
r = L.lifetime(1, 'months', null, at(2028, 1, 31, 9, 30), BIG);
check('2028-01-31 + 1 month = 2028-02-29', same(r.expires, at(2028, 2, 29, 9, 30)), String(r.expires));
r = L.lifetime(1, 'years', null, at(2028, 2, 29, 9, 30), BIG);
check('2028-02-29 + 1 year = 2029-02-28', same(r.expires, at(2029, 2, 28, 9, 30)), String(r.expires));

// The two a UTC implementation gets wrong in this zone.
r = L.lifetime(1, 'months', null, at(2026, 1, 30, 20, 0), BIG);
check('2026-01-30 20:00 local + 1 month = 2026-02-28 20:00 (UTC math gives Feb 27)',
    same(r.expires, at(2026, 2, 28, 20, 0)), String(r.expires));
r = L.lifetime(1, 'months', null, at(2026, 3, 1, 12, 0), BIG);
check('2026-03-01 12:00 EST + 1 month = 2026-04-01 12:00 EDT (UTC math gives 13:00)',
    same(r.expires, at(2026, 4, 1, 12, 0)) && r.minutes === 31 * 1440 - 60,
    String(r.expires) + ' ' + r.minutes);

// "Expires at" replaces the number and the unit, with the same subtraction.
r = L.lifetime(5, 'days', at(2026, 12, 9, 15, 35), now, 1440);
check('Expires at 90 minutes from now is 90 minutes', r.minutes === 90 && r.error === null, JSON.stringify(r));
r = L.lifetime(null, 'minutes', new Date(now.getTime() + 30000), now, 1440);
check('Expires at 30 seconds from now rounds up to 1 minute', r.minutes === 1 && r.error === null, JSON.stringify(r));

// The errors.
r = L.lifetime(25, 'hours', null, now, 1440);
check('25 hours over a 1440 maximum is the max error', r.error === 'max' && r.minutes === 1500, JSON.stringify(r));
r = L.lifetime(1, 'months', null, at(2026, 1, 1, 0, 0), 30 * 1440);
check('1 month from Jan 1 over a 30-day maximum is the max error', r.error === 'max', JSON.stringify(r));
r = L.lifetime(null, 'minutes', at(2026, 12, 9, 14, 0), now, 1440);
check('a past Expires at is the past error and has no minutes', r.error === 'past' && r.minutes === null, JSON.stringify(r));
r = L.lifetime(null, 'minutes', now, now, 1440);
check('Expires at equal to now is the past error', r.error === 'past', JSON.stringify(r));
r = L.lifetime(0, 'minutes', null, now, 1440);
check('0 minutes is the min error', r.error === 'min', JSON.stringify(r));
r = L.lifetime(-2, 'hours', null, now, 1440);
check('-2 hours is the min error', r.error === 'min', JSON.stringify(r));
// The page passes NaN for a number the browser could not parse ("2-").
r = L.lifetime(NaN, 'hours', null, now, 1440);
check('an unparseable number (NaN) is the min error, not the default', r.error === 'min', JSON.stringify(r));
r = L.lifetime(NaN, 'months', null, now, BIG);
check('an unparseable number of months is the min error', r.error === 'min', JSON.stringify(r));
r = L.lifetime(1e20, 'years', null, now, 1440);
check('a year count past what a Date holds is the max error', r.error === 'max', JSON.stringify(r));

// Nothing chosen: no minutes, so the server applies its default.
r = L.lifetime(null, 'minutes', null, now, 1440);
check('empty fields give no minutes and no error',
    r.minutes === null && r.expires === null && r.error === null, JSON.stringify(r));

// parseLocal reads a datetime-local value as local time.
check('parseLocal reads 2026-12-11T14:05 as local time',
    same(L.parseLocal('2026-12-11T14:05'), at(2026, 12, 11, 14, 5)));
check('parseLocal of an empty value is null', L.parseLocal('') === null);

// The preview line, from the PHP-rendered texts.
const texts = {
    preview: '%1$s (%2$s) · expires %3$s (this computer\'s clock)',
    minutesText: '%1$s min',
    hoursText: '%1$s h',
    defaultText: 'Default lifetime: 1 hour',
    errorPast: 'PAST',
    errorMin: 'MIN',
    errorMax: 'MAX'
};
let d = L.describe(L.lifetime(2, 'days', null, at(2026, 12, 9, 14, 5), BIG), texts);
check('2 days previews as 2880 min (48 h) with the local expiry',
    d.text === '2880 min (48 h) · expires 2026-12-11 14:05 (this computer\'s clock)' && !d.error, d.text);
d = L.describe(L.lifetime(5, 'minutes', null, at(2026, 3, 1, 9, 0), 1440), texts);
check('the preview date is zero-padded local YYYY-MM-DD HH:MM',
    d.text.indexOf('expires 2026-03-01 09:05 ') > 0, d.text);
d = L.describe(L.lifetime(90, 'minutes', null, now, 1440), texts);
check('90 minutes previews as 90 min (1.5 h)', d.text.indexOf('90 min (1.5 h) · ') === 0, d.text);
d = L.describe(L.lifetime(null, 'minutes', null, now, 1440), texts);
check('empty fields preview the default lifetime', d.text === 'Default lifetime: 1 hour' && !d.error, d.text);
check('each error previews its own text',
    L.describe({minutes: 1500, expires: now, error: 'max'}, texts).text === 'MAX'
    && L.describe({minutes: 0, expires: now, error: 'min'}, texts).text === 'MIN'
    && L.describe({minutes: null, expires: now, error: 'past'}, texts).text === 'PAST'
    && L.describe({minutes: null, expires: now, error: 'past'}, texts).error === true);

process.exit(failed ? 1 : 0);
NODEEOF
if [[ $? -eq 0 ]]; then
    PASS=$((PASS + 1))
else
    FAIL=$((FAIL + 1))
fi

echo "$PASS passed, $FAIL failed"
[[ $FAIL -eq 0 ]]
