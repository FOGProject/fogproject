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
if (start < 0 || !/stateSection\(s\) \+ bindingSection\(s\)/.test(source)) {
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
// The parts that need a page run on a double that keeps the markup, text, data and values it gets.
const cut = (from, to) => {
    const at = source.indexOf(from), end = source.indexOf(to, at);
    if (at < 0 || end < 0) { console.log('FAIL: not found: ' + from); process.exit(1); }
    return source.slice(at, end + to.length);
};
function page(checked = []) {
    const seen = {html: '', text: [], data: {}, values: {}, focus: [], click: {}};
    const node = selector => {
        const api = {
            text: value => { seen.text.push(value); return api; },
            data: (key, value) => {
                if (typeof key === 'object') { Object.assign(seen.data, key); return api; }
                if (value === undefined) { return seen.data[key]; }
                seen.data[key] = value;
                return api;
            },
            val: value => { if (value === undefined) { return ''; } seen.values[selector] = value; return api; },
            trigger: event => { if (event === 'focus') { seen.focus.push(selector); } return api; },
            on: (event, target, run) => { if (run) { seen.click[target] = run; } return api; },
            is: state => state === ':checked' && checked.includes(selector),
            find: inner => node(inner)
        };
        ['append', 'appendTo', 'empty', 'closest', 'prop'].forEach(name => { api[name] = () => api; });
        return api;
    };
    const $ = markup => { if (typeof markup === 'string') { seen.html += markup; } return node(markup); };
    $.each = (list, run) => Object.keys(list).forEach(key => run(key, list[key]));
    return {$: $, seen: seen};
}
const compare = bound => {
    const {$, seen} = page(), side = {name: 'n', macs: ['m'], uuid: 'u', serial: 's'};
    new Function('$', 't', 'document', cut('  function showHostComparison(', '\n  }\n') + '; return showHostComparison;')(
        $, key => key, {createTextNode: String}
    )($('panel'), {review: 'r', source: side, local: side, warning: true, bound: bound});
    return seen;
};
const conflict = (local, imageAssignments = false, fields = ['mac'], checked = []) => {
    const {$, seen} = page(imageAssignments ? ['.remoteserver-apply-images'] : checked);
    const item = Object.assign({type: 'host', id: 928, fields: fields}, local ? {local: {id: local, name: 'x'}} : {});
    new Function('$', 't', 'post', 'root', 'refreshSchedule', cut('  function applyExport(', '\n  }\n')
        + cut("  root.on('click', '.remoteserver-review-host'", '\n  });\n') + '; return applyExport;')(
        $, key => key, (sub, fields, done) => {
            seen.apply = fields;
            done(null, {details: [], conflicts: [item]});
        }, $('root'), () => {}
    )($('button'), '');
    // Only a link that was drawn can be clicked.
    if (/remoteserver-review-host/.test(seen.html)) { seen.click['.remoteserver-review-host'].call('link'); }
    return seen;
};
const card = (summary, config = {}) => new Function('$', 't', 'e', cut('  function scheduleSection(s) {', '\n  }\n')
    + '; return scheduleSection;')(page().$, key => key === 'apply-sites' ? '[]' : key, String)(
    {schedule: Object.assign({status: 'success', ready: true, groupIds: [], summary: summary}, config)});
const pair = compare(false), bound = compare(true), known = conflict(11, true), hidden = conflict(0);
Object.assign(checks, {
    'an unbound pair can be bound': /remoteserver-bind-host/.test(pair.html) && !pair.text.includes('hosts-bound'),
    'a bound pair says so and has no Bind button': !/remoteserver-bind-host|remoteserver-binding-ack/.test(bound.html)
        && bound.text.includes('hosts-bound') && !bound.text.includes('host-binding-effect'),
    'Compare hosts fills in both IDs': known.values['.remoteserver-binding-source'] === 928
        && known.values['.remoteserver-binding-local'] === 11 && known.focus.includes('.remoteserver-compare-hosts')
        && known.text.some(text => /source-host-id 928.*local-host-id 11/.test(text)),
    'a local host that is not named clears an ID from another conflict': hidden.values['.remoteserver-binding-source'] === 928
        && hidden.values['.remoteserver-binding-local'] === '' && hidden.focus.includes('.remoteserver-binding-local')
        && !hidden.text.some(text => /local-host-id/.test(text)),
    'an image assignment conflict has no Compare hosts link': /remoteserver-review-host/.test(known.html)
        && !/remoteserver-review-host/.test(conflict(0, false, ['imageAssignment']).html),
    'the schedule card says when the source cannot share image assignments':
        /schedule-images-unsupported/.test(card({imageAssignmentsUnsupported: true}))
        && !/schedule-images-unsupported/.test(card({imageAssignmentsUnsupported: false})),
    'manual Apply sends image assignments only when selected': known.apply.imageAssignments === '1' && hidden.apply.imageAssignments === '',
    'a host settings conflict has no Compare hosts link':
        !/remoteserver-review-host/.test(conflict(0, false, ['settings.kernelArgs']).html),
    'the schedule card says when the source cannot share host settings':
        /schedule-settings-unsupported/.test(card({hostSettingsUnsupported: true}))
        && !/schedule-settings-unsupported/.test(card({hostSettingsUnsupported: false})),
    'the schedule card has the host settings box, not ticked until it is stored':
        /name="hostSettings" value="1">/.test(card({})) && /apply-host-settings-help/.test(card({}))
        && /name="hostSettings" value="1" checked>/.test(card({}, {hostSettings: true})),
    'manual Apply sends host settings only when selected':
        conflict(0, false, ['mac'], ['.remoteserver-apply-host-settings']).apply.hostSettings === '1'
        && hidden.apply.hostSettings === '',
});
const failed = Object.keys(checks).filter(name => !checks[name]);
failed.forEach(name => console.log('FAIL: ' + name));
if (failed.length) { process.exit(1); }
console.log('ok  ' + Object.keys(checks).length + ' checks passed');
JS
