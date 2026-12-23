#!/bin/sh
# Two page rules of #3414, run in node against the shipped functions:
#  - the share editor leaves out the key of a section it does not show, and
#    sends an empty list for a section it shows with nothing ticked;
#  - an answer with both a msg and a warning shows both, as a warning.
#
# Usage: sh tests/shares-and-import-notice-js.test.sh
# Exit status 0 = pass or skip, 1 = fail.
if ! command -v node >/dev/null 2>&1; then
    echo "SKIP shares and import notice: node is not installed"
    exit 0
fi
cd "$(dirname "$0")/.." || exit 1
node - <<'JS'
const fs = require('fs');
const dir = 'packages/web/management/js/fog/';
const fails = [];
const same = (what, want, got) => {
    if (JSON.stringify(want) !== JSON.stringify(got)) {
        fails.push(what + ': want ' + JSON.stringify(want) + ', got ' + JSON.stringify(got));
    }
};
// The text of one function, from its first line to the line that closes it.
const cut = (file, start, end) => {
    const text = fs.readFileSync(dir + file, 'utf8');
    const from = text.indexOf(start);
    if (from < 0) {
        fails.push(file + ' has no ' + start);
        return '';
    }
    return text.slice(from, text.indexOf(end, from) + end.length);
};

const picker = cut('fog.filters.js', '    function checkedIds(', '\n    }\n')
    + cut('fog.filters.js', '    function pickedShares(', '\n    }\n');
if (!fails.length) {
    // A form as [id, ticked] pairs; it answers the two selectors in use.
    const form = boxes => {
        const all = selector => {
            const prefix = /\[id\^="([^"]+)"\]/.exec(selector)[1];
            return boxes.filter(b => b[0].startsWith(prefix) && (b[1] || !selector.endsWith(':checked')))
                .map(b => ({ value: b[0].split('-')[2] }));
        };
        return { querySelectorAll: all, querySelector: s => all(s)[0] || null };
    };
    const pickedShares = new Function(picker + 'return pickedShares;')();
    same('a hidden section has no key', { users: [2], roles: [] },
        pickedShares(form([['fogshare-users-2', true], ['fogshare-users-6', false], ['fogshare-roles-5', false]])));
    same('every section shown, nothing ticked', { users: [], groups: [], roles: [] },
        pickedShares(form([['fogshare-users-2', false], ['fogshare-groups-7', false], ['fogshare-roles-5', false]])));
    same('no section shown', {}, pickedShares(form([])));
    const uses = fs.readFileSync(dir + 'fog.filters.js', 'utf8').split('pickedShares(').length - 2;
    same('both forms use it', 2, uses);
}

const notify = cut('fog.common.js', '$.notifyFromAPI = function(', '\n};\n');
const shown = res => {
    const out = [];
    const $ = { notify: (title, msg, type) => out.push(type, msg), debugLog: () => {} };
    new Function('$', notify)($);
    $.notifyFromAPI(res);
    return out;
};
same('msg and warning', ['warning', 'Imported: 1.\nIn no site.'], shown({ title: 't', msg: 'Imported: 1.\n', warning: 'In no site.' }));
same('msg only', ['success', 'Saved.'], shown({ title: 't', msg: 'Saved.' }));
same('warning only', ['warning', 'Careful.'], shown({ title: 't', warning: 'Careful.' }));

if (fails.length) {
    console.error('FAIL:\n  - ' + fails.join('\n  - '));
    process.exit(1);
}
console.log('ok  the share editor and the import notice');
JS
