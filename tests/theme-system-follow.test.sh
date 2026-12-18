#!/bin/bash
# theme.js in "follow the system" mode must re-apply the theme when the OS
# switches between light and dark while the page is open.
#
# The listener read the preference from an undefined variable, `toggle`, so
# every OS change threw a ReferenceError and the page kept the old theme
# until the next navigation. This runs the real theme.js under node with a
# minimal DOM stub, fires the media-query change, and checks the result.
set -eu
root=$(cd "$(dirname "$0")/.." && pwd)
command -v node >/dev/null 2>&1 || { echo "skip: node is not installed"; exit 0; }
harness=$(mktemp)
trap 'rm -f "$harness"' EXIT
cat > "$harness" <<'JS'
const fs = require('fs');
const src = fs.readFileSync(process.argv[2], 'utf8');
let dark = false;
const mqListeners = [];
const attrs = {};
const carrier = {
    a: { 'data-theme-pref': '' },
    getAttribute(k) { return k in this.a ? this.a[k] : null; },
    setAttribute(k, v) { this.a[k] = String(v); }
};
const domListeners = {};
global.window = {
    matchMedia() {
        return {
            get matches() { return dark; },
            addEventListener(t, f) { mqListeners.push(f); }
        };
    }
};
global.CustomEvent = function (t, o) { this.type = t; this.detail = o && o.detail; };
global.document = {
    cookie: '',
    documentElement: { setAttribute(k, v) { attrs[k] = v; } },
    getElementById(id) { return id === 'themePref' ? carrier : null; },
    querySelectorAll() { return []; },
    addEventListener(t, f) { (domListeners[t] = domListeners[t] || []).push(f); },
    dispatchEvent() {}
};
new Function(src)();
(domListeners.DOMContentLoaded || []).forEach((f) => f());
if (attrs['data-bs-theme'] !== 'light') {
    console.error('FAIL: the first apply did not resolve light');
    process.exit(1);
}
if (mqListeners.length !== 1) {
    console.error('FAIL: theme.js registered ' + mqListeners.length + ' media listeners, expected 1');
    process.exit(1);
}
dark = true;
try {
    mqListeners[0]();
} catch (e) {
    console.error('FAIL: the system-change listener threw: ' + e);
    process.exit(1);
}
if (attrs['data-bs-theme'] !== 'dark') {
    console.error('FAIL: system mode did not follow the OS to dark');
    process.exit(1);
}
// A forced choice must not follow the OS.
carrier.a['data-theme-pref'] = 'light';
attrs['data-bs-theme'] = 'light';
mqListeners[0]();
if (attrs['data-bs-theme'] !== 'light') {
    console.error('FAIL: a forced light choice followed the OS');
    process.exit(1);
}
console.log('ok: system mode follows the OS live, and a forced choice does not');
JS
node "$harness" "$root/packages/web/management/js/fog/theme.js"
