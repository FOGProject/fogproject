#!/usr/bin/env sh
#
# The schema page shows the "database is not running" panel when the database
# is down (forum topic 18345).
#
# status/dbrunning.php answers HTTP 500 when it cannot connect. jQuery calls an
# $.ajax error handler for a 500, never success. fog.schema.js handled only
# success, so a stopped database showed an empty card: no button, no panel, no
# reason. Every page redirects to ?node=schema while the database is down, so
# an admin read it as a schema update with nothing to click.
#
# This runs the real fog.schema.js under node against a small jQuery stub,
# answers its status check with the body dbrunning.php sends, and checks the
# panel and the reason are visible. It also checks that a check still in
# flight is never cut off by the next one: a database host that is slow to
# refuse used to have every check aborted after 2 seconds, which left the same
# empty card.
#
# Usage: sh tests/schema-page-db-down.test.sh [path/to/fog.schema.js]
# Needs node. Skips (exit 0) when it is absent.
# Exit status 0 = pass or skip, 1 = fail.

testdir=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
JS=${1:-"$testdir/../packages/web/management/js/fog/schema/fog.schema.js"}
PAGE=${2:-"$testdir/../packages/web/src/Pages/SchemaUpdaterPage.php"}

[ -f "$JS" ] || {
    echo "FAIL: $JS not found"
    exit 1
}
[ -f "$PAGE" ] || {
    echo "FAIL: $PAGE not found"
    exit 1
}

# The page markup. These need no node, so they run first.
pagefail=0
# The stopped panel names the config file the installer writes, in commons/.
# It used to build src/fog/config.class.php, which does not exist.
if grep -q "'commons' . DS . 'config.class.php'" "$PAGE"; then
    echo "ok   the stopped panel names commons/config.class.php"
else
    echo "FAIL the stopped panel names commons/config.class.php"
    pagefail=1
fi
# The "Click here to login" link is closed. Left open, it wrapped the stopped
# panel and every later block in one link.
if awk "/id=\"completed\"/,/id=\"stoppeddb\"/" "$PAGE" | grep -q "</a>"; then
    echo "ok   the login link in #completed is closed"
else
    echo "FAIL the login link in #completed is closed"
    pagefail=1
fi

command -v node >/dev/null 2>&1 || {
    echo "SKIP: node is not installed"
    exit $pagefail
}

node - "$JS" <<'EOF' || exit 1
const fs = require('fs');
const src = fs.readFileSync(process.argv[2], 'utf8');

// One element per selector, tracking only its classes and text.
const els = {};
function el(sel) {
    if (!els[sel]) {
        const classes = new Set(['d-none']);
        let text = '';
        const e = {
            addClass(c) { classes.add(c); return e; },
            removeClass(c) { classes.delete(c); return e; },
            text(t) { if (t === undefined) { return text; } text = t; return e; },
            on() { return e; },
            prop() { return e; },
            visible() { return !classes.has('d-none'); },
        };
        els[sel] = e;
    }
    return els[sel];
}
let ajaxOpts = null;
let aborts = 0;
const $ = (sel) => el(sel);
// A request is "sent" here, so beforeSend runs as jQuery would run it.
$.ajax = (opts) => {
    ajaxOpts = opts;
    if (opts.beforeSend) { opts.beforeSend(); }
    return { abort() { aborts++; } };
};
const Pace = { ignore: (fn) => fn() };
// Timers are recorded, never run, so the test decides what happens next.
let timers = [];
const setTimeout = (fn) => { timers.push(fn); return timers.length; };
const clearTimeout = () => {};

// Answer the current check the way jQuery would: one handler, then complete.
function answer(handler, ...args) {
    if (ajaxOpts[handler]) { ajaxOpts[handler](...args); }
    if (ajaxOpts.complete) { ajaxOpts.complete(); }
}

new Function('jQuery', 'Pace', 'setTimeout', 'clearTimeout', src)(
    $, Pace, setTimeout, clearTimeout
);

let failed = 0;
function check(name, ok) {
    console.log((ok ? 'ok   ' : 'FAIL ') + name);
    if (!ok) { failed++; }
}

check('the page starts a status check', ajaxOpts !== null);

// A slow check: no answer yet. Nothing may be queued to cut it off.
check('a check in flight queues no second check', timers.length === 0);
timers.forEach((fn) => fn());
check('a check in flight is never aborted', aborts === 0);

// Exactly what dbrunning.php sends with HTTP 500 when the DB refuses.
const body = {
    running: false,
    redirect: false,
    error: 'SQLSTATE[HY000] [2002] Connection refused',
};
answer('error', { status: 500, responseJSON: body }, 'error',
    'Internal Server Error');
check('HTTP 500 shows the database-stopped panel', el('#stoppeddb').visible());
check('HTTP 500 shows the reason', el('#dberror').visible()
    && el('#dberror').text() === body.error);
check('HTTP 500 keeps the update button hidden', !el('.runningdb').visible());
check('HTTP 500 schedules the next check', timers.length === 1);

// The next check finds the database running again.
const pending = timers;
timers = [];
pending.forEach((fn) => fn());
answer('success', { running: true, redirect: false });
check('a running database shows the button', el('.runningdb').visible());
check('a running database hides the panel', !el('#stoppeddb').visible());
check('a running database stops the checks', timers.length === 0);

process.exit(failed ? 1 : 0);
EOF
exit $pagefail
