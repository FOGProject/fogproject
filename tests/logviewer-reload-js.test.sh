#!/bin/bash
#
# The Log Viewer reloads the log in one chain, stops on Pause, and never draws
# the answer of a log that the user left (#4283).
#
# Runs the real fog.logviewer.list.js in jsdom (tests/lib/fog-page.js). Only the
# request, the preferences and the 10 second timer are made here.
#
# Usage: bash tests/logviewer-reload-js.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u
cd "$(dirname "$0")/.." || exit 1
if ! command -v node >/dev/null 2>&1; then
    [ -n "${CI:-}" ] && { echo "FAIL: node is not installed"; exit 1; }
    echo "SKIP: node is not installed"
    exit 0
fi

node <<'NODEEOF'
const fs = require('fs');
const fog = require('./tests/lib/fog-page.js');
const { check, finish } = fog;
const script = fs.readFileSync('./packages/web/management/js/fog/logviewer/fog.logviewer.list.js', 'utf8');

// The page with its script. Nothing answers and no timer runs by itself.
const open = () => {
  const win = fog.open('<form id="logviewer-form"><select id="logToView"><option value="A||a.log">A</option>'
    + '<option value="B||b.log">B</option></select><select id="linesToView"><option>20</option></select>'
    + '<input type="checkbox" id="reverse"><button id="logreload-toggle" data-pause-label="Pause"'
    + ' data-resume-label="Resume"></button></form><div id="logsGoHere"></div>');
  const { $ } = win;
  const page = { requests: [], timers: new Map(), prefs: [] };
  let last = 0;
  win.Pace.ignore = (send) => send();
  win.fogPrefFetch = (key, done) => page.prefs.push(done);
  win.fogPrefStore = () => {};
  $.post = (url, data, done) => {
    const answer = $.Deferred();
    page.requests.push({ ip: data.ip, answer });
    return answer.done(done).promise();
  };
  win.setTimeout = (run, ms) => { page.timers.set(++last, run); return last; };
  win.clearTimeout = (id) => page.timers.delete(id);
  win.eval(script);
  page.ready = () => page.prefs.forEach((done) => done(null, ''));
  page.pick = (value) => $('#logToView').val(value).trigger('change');
  page.toggle = () => $('#logreload-toggle').trigger('click');
  page.text = () => $('#logsGoHere pre').text();
  page.tick = () => { const [id, run] = [...page.timers][0]; page.timers.delete(id); run(); };
  return page;
};

let page = open();
page.ready();
page.requests[0].answer.reject({ responseJSON: { error: 'Internal <b>&amp;</b>.', code: 'server.internal', instance: 'urn:fog:request:0123abcd0123abcd0123abcd0123abcd' } });
check('an internal error shows its reference, and its text as it is (#4617)', 'Internal <b>&amp;</b>.\nReference: 0123abcd0123abcd0123abcd0123abcd', page.text());

page = open();
page.ready();
page.requests[0].answer.resolve('one');
check('an answer is drawn', 'one', page.text());
check('an answer starts one timer', 1, page.timers.size);
page.tick();
page.requests[1].answer.reject({ responseText: 'Unauthorized' });
check('a failure shows its reason', 'Unauthorized', page.text());
check('a failure starts one timer', 1, page.timers.size);

page.tick();
page.requests[2].answer.reject({ responseJSON: { error: 'No permission' }, responseText: '{}' });
check('a refused permission shows its text', 'No permission', page.text());

page.tick();
page.toggle();
page.requests[3].answer.resolve('three');
check('an answer after Pause is drawn', 'three', page.text());
check('an answer after Pause starts no timer', 0, page.timers.size);
page.toggle();
check('Resume asks again', 5, page.requests.length);

page = open();
page.ready();
page.pick('B||b.log');
page.requests[1].answer.resolve('log of B');
page.requests[0].answer.resolve('log of A');
check('a late answer of the log before is not drawn', 'log of B', page.text());
check('a late answer starts no second timer', 1, page.timers.size);

page = open();
page.pick('B||b.log');
page.requests[0].answer.resolve('log of B');
page.ready();
page.requests[1].answer.resolve('log of B');
check('the first load leaves one timer', 1, page.timers.size);
finish();
NODEEOF
