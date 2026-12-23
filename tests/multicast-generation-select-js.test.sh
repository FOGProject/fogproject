#!/bin/bash
#
# The generation select of the multicast forms.
#
#   tests/multicast-generation-select-js.test.sh
#
# $.bindMulticastGeneration() in fog.common.js fills the select from a
# catalog. A generation that a multicast cannot send is shown, disabled. The
# function runs here under plain node, with small stand-ins for jQuery.
#
# Needs node; skips when it is absent.
#
# Exit status 0 = pass or skip, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SCRIPT="$HERE/../packages/web/management/js/fog/fog.common.js"

[[ -f $SCRIPT ]] || { echo "ERROR: $SCRIPT not found" >&2; exit 1; }
command -v node >/dev/null 2>&1 || { echo "SKIP: node is not installed"; exit 0; }

node - "$SCRIPT" <<'NODEEOF'
'use strict';

const source = require('fs').readFileSync(process.argv[2], 'utf8');
const found = /^\$\.bindMulticastGeneration = function\(form\) \{\n[\s\S]*?^\};$/m.exec(source);
if (!found) {
    console.log('FAIL: $.bindMulticastGeneration was not found');
    process.exit(1);
}

let failed = 0;
function check(name, got, want) {
    const ok = JSON.stringify(got) === JSON.stringify(want);
    console.log((ok ? 'PASS: ' : 'FAIL: ') + name
        + (ok ? '' : '\n      got ' + JSON.stringify(got)));
    failed += ok ? 0 : 1;
}

function Option(text, value) {
    this.text = text;
    this.value = value;
    this.disabled = false;
}
const $ = {each: (items, call) => Object.keys(items).forEach(key => call(key, items[key]))};
new Function('$', 'Option', found[0])($, Option);

const catalog = {10: {
    'archive:1': {label: 'one', disabled: true},
    'archive:0': {label: 'zero', disabled: false}
}};
let options = [], imageID = '10', changed = null;
const generation = {
    length: 1,
    data: () => catalog,
    find: () => ({text: () => 'Current'}),
    empty: () => { options = []; return generation; },
    append: option => { options.push(option); return generation; },
    trigger: () => generation
};
const image = {
    length: 1,
    val: () => imageID,
    on: (name, call) => { changed = call; return image; },
    trigger: () => { changed(); return image; }
};
$.bindMulticastGeneration({find: selector => '[name="image"]' === selector ? image : generation});

const shown = () => options.map(option => [option.value, option.text, option.disabled]);
check('the generation that cannot be sent is shown and disabled', shown(),
    [['current', 'Current', false], ['archive:1', 'one', true], ['archive:0', 'zero', false]]);
imageID = '11';
changed();
check('an image with no generation offers Current only', shown(), [['current', 'Current', false]]);

process.exit(failed ? 1 : 0);
NODEEOF
