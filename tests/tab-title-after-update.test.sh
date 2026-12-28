#!/bin/bash
#
# A save on an edit page keeps the browser tab title. The save wrote the page
# heading into document.title, so the tab lost " | FOG Project" until a reload.
# A page from the menu keeps the server name in front of the title, too.
#
# Runs the real fog.common.js in jsdom (tests/lib/fog-page.js).
#
# Usage: bash tests/tab-title-after-update.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
if ! command -v node >/dev/null 2>&1; then
    [ -n "${CI:-}" ] && { echo "FAIL: node is not installed"; exit 1; }
    echo "SKIP: node is not installed"
    exit 0
fi

export FOG_TEST_ROOT="$ROOT"
node - <<'NODEEOF'
const page = require(process.env.FOG_TEST_ROOT + '/tests/lib/fog-page.js');

// Saves the form with a new name, and gives the tab title and the heading.
function save(title, heading, oldName, newName) {
    const win = page.open('<small id="pageTitle"></small>'
        + '<form id="host-general-form"><input id="name"></form><button id="general-send"></button>');
    const $ = win.jQuery;
    win.document.title = title;
    $('#pageTitle').text(heading);
    $('#name').val(oldName);
    $.fn.processForm = function(done) { done(null, {}); };
    $.registerGeneralTab({formSel: '#host-general-form', nameInputSel: '#name'});
    $('#name').val(newName);
    $('#general-send').trigger('click');
    return [win.document.title, $('#pageTitle').text()];
}

page.check('a save without a new name keeps the tab title',
    ['Edit: pc1 ID: 1 | FOG Project', 'Edit: pc1 ID: 1'],
    save('Edit: pc1 ID: 1 | FOG Project', 'Edit: pc1 ID: 1', 'pc1', 'pc1'));
page.check('a new name shows in the tab and in the heading',
    ['Edit: pc2 ID: 1 | FOG Project', 'Edit: pc2 ID: 1'],
    save('Edit: pc1 ID: 1 | FOG Project', 'Edit: pc1 ID: 1', 'pc1', 'pc2'));
page.check('text before the heading stays, also when it has the old name',
    ['Site: pc1 \u00b7 Edit: pc2 ID: 1 | FOG Project', 'Edit: pc2 ID: 1'],
    save('Site: pc1 \u00b7 Edit: pc1 ID: 1 | FOG Project', 'Edit: pc1 ID: 1', 'pc1', 'pc2'));
page.check('a name with $& is text',
    ['Edit: a$&b ID: 1 | FOG Project', 'Edit: a$&b ID: 1'],
    save('Edit: pc1 ID: 1 | FOG Project', 'Edit: pc1 ID: 1', 'pc1', 'a$&b'));
page.check('a name with two spaces is found in the tab title',
    ['Edit: lab 2 ID: 1 | FOG Project', 'Edit: lab 2 ID: 1'],
    save('Edit: lab  1 ID: 1 | FOG Project', 'Edit: lab  1 ID: 1', 'lab  1', 'lab 2'));

// Opens a page from the menu, on a server with this name.
function menu(serverName) {
    const win = page.open('<a class="fog-server-identity" data-label="' + serverName + '"></a>'
        + '<ul class="sidebar-menu"><li class="nav-item"><a class="nav-link ajax-page-link" id="image"'
        + ' href="../management/index.php?node=image">Images</a></li></ul><div id="ajaxPageWrapper"></div>');
    const $ = win.$;
    $.fx.off = true;
    $.ajax = () => $.Deferred().resolve('', 'success', {
        getResponseHeader: name => name === 'X-FOG-PageTitle' ? 'All%20Images%20%7C%20FOG%20Project'
            : /Stylesheets|JavaScripts/.test(name) ? '[]' : null,
    }).promise();
    $('#image')[0].click();
    return win.document.title;
}

page.check('a page from the menu keeps the server name', 'Site A \u00b7 All Images | FOG Project', menu('Site A'));
page.check('a server without a name adds nothing', 'All Images | FOG Project', menu(''));
page.finish();
NODEEOF
