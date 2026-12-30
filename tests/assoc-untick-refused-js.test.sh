#!/bin/bash
#
# A refused tick or untick puts the box back to the state of the server, and
# sends no second request (#4386).
#
# Runs the real $.checkItemUpdate() and $.apiCall() of fog.common.js in jsdom
# (tests/lib/fog-page.js), from a change event as an association list does.
# Only $.ajax and the list are made here.
#
# Usage: bash tests/assoc-untick-refused-js.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u
cd "$(dirname "$0")/.." || exit 1
if ! command -v node >/dev/null 2>&1; then
    [ -n "${CI:-}" ] && { echo "FAIL: node is not installed"; exit 1; }
    echo "SKIP: node is not installed"
    exit 0
fi

node <<'NODEEOF'
const { open, check, finish } = require('./tests/lib/fog-page.js');

// One list with one box. A person clicks it, and the server answers.
const click = (ticked, answer) => {
  const win = open('<button id="send" method="post" action="?node=group&sub=edit"></button>'
    + '<input type="checkbox" class="associated" value="7"' + (ticked ? ' checked' : '') + '>');
  const { $ } = win;
  const box = win.document.querySelector('.associated');
  const seen = { requests: [], changes: 0, draws: 0, done: 0 };
  const table = { draw: () => { seen.draws++; }, rows: () => ({ deselect: () => {} }) };
  win.Pace.track = (send) => send();
  $.notifyFromAPI = () => {};
  $.ajax = (url, options) => { seen.requests.push(options); };
  $(box).on('change', function(e) {
    seen.changes++;
    $.checkItemUpdate(table, this, e, $('#send'), undefined, () => { seen.done++; });
  });
  box.click();
  seen.asked = Object.keys(seen.requests[0].data)[0];
  seen.before = box.checked;
  answer(seen.requests[0]);
  return [seen.asked, seen.before, box.checked, seen.requests.length, seen.changes, seen.draws, seen.done];
};
const refuse = (request) => request.error({ status: 403, responseJSON: { error: 'No permission' } });
const accept = (request) => request.success({ msg: 'Done' });

// What is asked, the box before the answer, the box after it, and the number
// of requests, change events, redraws and done callbacks.
check('a refused untick ticks the box again', ['confirmdel', false, true, 1, 1, 0, 0], click(true, refuse));
check('a refused tick unticks the box again', ['confirmadd', true, false, 1, 1, 0, 0], click(false, refuse));
check('an accepted untick stays', ['confirmdel', false, false, 1, 1, 1, 1], click(true, accept));
check('an accepted tick stays', ['confirmadd', true, true, 1, 1, 1, 1], click(false, accept));
finish();
NODEEOF
