#!/bin/sh
# The Host binding part of a Remote FOG card. Release must stay when the pin or
# the token of the pairing is not ready. Compare needs a pairing that is ready.
set -eu
cd "$(dirname "$0")/.."
command -v node >/dev/null 2>&1 || { echo "SKIP: node is not installed"; exit 0; }
node - packages/web/management/js/fog/remoteserver/fog.remoteserver.list.js <<'JS'
const source = require('fs').readFileSync(process.argv[2], 'utf8');
const start = source.indexOf('  function bindingSection(s) {');
const body = source.slice(start, source.indexOf('\n  }\n', start) + 4);
if (start < 0 || !/stateSection\(s\) \+ scheduleSection\(s\) \+ bindingSection\(s\)/.test(source)) {
    console.log('FAIL: every card must draw the Host binding part');
    process.exit(1);
}
const draw = (state, may) => new Function('t', 'e', 'states', body + '; return bindingSection;')(
    key => key === 'may-bind-host' ? may : key, String, {ready: 'ready'}
)({id: 7, state: state});
const checks = {
    'a ready pairing has compare and release': /compare-hosts/.test(draw('ready', '1')) && /release-host/.test(draw('ready', '1')),
    'a pairing that is not ready keeps release': /release-host/.test(draw('pinChanged', '1')) && /binding-local/.test(draw('pinChanged', '1')),
    'a pairing that is not ready has no compare': !/compare-hosts|binding-source/.test(draw('pinChanged', '1')),
    'a user who may not bind sees nothing': draw('ready', '') === '',
};
const failed = Object.keys(checks).filter(name => !checks[name]);
failed.forEach(name => console.log('FAIL: ' + name));
if (failed.length) { process.exit(1); }
console.log('ok  ' + Object.keys(checks).length + ' checks passed');
JS
