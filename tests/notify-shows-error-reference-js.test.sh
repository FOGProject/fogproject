#!/bin/bash
#
# The toast of an internal failure shows the reference that its text asks the
# user to quote, as the server log has it (#4543). No other answer changes.
#
# Runs the real $.notifyFromAPI() of fog.common.js in jsdom
# (tests/lib/fog-page.js). Only $.notify and $.debugLog are made here.
#
# Usage: bash tests/notify-shows-error-reference-js.test.sh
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

const { $ } = open('');
let shown;
$.notify = (title, body, type) => { shown = [title, body, type]; };
$.debugLog = () => {};
const toast = (res) => {
  $.notifyFromAPI(res);
  return shown;
};

const id = '0123456789abcdef0123456789abcdef';
const text = 'An internal error occurred. Give the reference to your administrator.';
const problem = (code, more) => ({ title: 'Error', error: text, code, ...more });
const instance = 'urn:fog:request:' + id;

['server.database', 'server.internal'].forEach((code) => {
  check(code + ' with an instance shows the reference', ['Error', text + '\nReference: ' + id, 'error'],
    toast(problem(code, { instance })));
});
check('a 409 with an instance does not', ['Error', 'Already there.', 'error'],
  toast({ title: 'Error', error: 'Already there.', code: 'request.conflict', status: 409, instance }));
check('server.internal without an instance keeps its text', ['Error', text, 'error'],
  toast(problem('server.internal')));
check('an empty instance adds nothing', ['Error', text, 'error'],
  toast(problem('server.internal', { instance: '' })));
check('a success answer is as before', ['Saved', 'Done.', 'success'],
  toast({ title: 'Saved', msg: 'Done.' }));

// A dialog that shows the text itself has the reference too (#4556).
const holder = open('<div id="task-modal"><div class="modal-dialog"></div></div><div id="task-form-holder"></div>');
holder.$.notify = () => {};
holder.$.debugLog = () => {};
holder.$.taskFormFailed({ status: 500, statusText: 'x', responseJSON: problem('server.internal', { instance }) }, 'Deploy');
check('the tasking dialog shows it', text + '\nReference: ' + id, holder.$('#task-form-holder').text());
finish();
NODEEOF
