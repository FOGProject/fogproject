#!/bin/bash
#
# The Log Viewer and the Dashboard show what a storage node sends as text
# (#4214).
#
# status/logtoview.php escapes a log, but the answer of another node arrives as
# that node sent it. The disk usage chart shows the error and the title that
# the node sends. Both went into the page as HTML.
#
# This runs the real fog.logviewer.list.js and fog.dashboard.js in jsdom
# (tests/lib/fog-page.js). Only the answers of the server are made here.
#
# Usage: bash tests/node-answers-escape-in-js.test.sh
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
const script = (win, file) => win.eval(
  fs.readFileSync('packages/web/management/js/fog/' + file, 'utf8')
);
const raw = 'x<img src="q">';

// The Log Viewer, on a log of this name, when the server answers this text.
const viewer = (file, answer) => {
  const win = fog.open('<form id="logviewer-form"><select id="logToView"><option></option></select>'
    + '<select id="linesToView"><option>20</option></select><input type="checkbox" id="reverse">'
    + '<button id="logreload-toggle"></button></form><div id="logsGoHere"></div>');
  win.document.querySelector('#logToView option').value = 'aXA=||' + file;
  win.Pace.ignore = (work) => work();
  win.fogPrefFetch = (key, done) => done(null, null);
  win.$.post = (url, data, success) => {
    success(answer);
    return win.$.Deferred().resolve().promise();
  };
  script(win, 'logviewer/fog.logviewer.list.js');
  const box = win.document.getElementById('logsGoHere');
  const shown = {
    images: box.querySelectorAll('img').length,
    title: box.querySelector('.card-title').textContent,
    log: box.querySelector('pre').textContent,
  };
  win.close();
  return shown;
};

check('a raw log and a file name show as text',
  { images: 0, title: '/var/log/' + raw, log: raw }, viewer('/var/log/' + raw, raw));
check('a log that the server escaped is not escaped twice',
  { images: 0, title: '/var/log/a.log', log: 'a <b> & "c"' },
  viewer('/var/log/a.log', 'a &lt;b&gt; &amp; &quot;c&quot;'));

// The Dashboard, when the node answers the disk usage call with an error.
const win = fog.open('<select class="nodeid"><option value="7">n</option></select>'
  + '<div id="graph-diskusage"></div>');
const asked = [];
win.Pace.ignore = (work) => work();
win.Chart = function() {};
win.Chart.defaults = { animation: {} };
win.$.fogOverview = { IMAGING_KIND_COLORS: {} };
win.$.fogLoadNotices = function() {};
win.$.fn.select2 = function() { return this; };
win.$.fn.setLoading = function() { return this; };
win.$.ajax = (options) => {
  asked.push(options.url);
  if (/sub=diskusage/.test(options.url)) {
    options.success({ error: raw, title: raw, free: 0, used: 0 });
  }
  return win.$.Deferred().promise();
};
script(win, 'dashboard/fog.dashboard.js');
win.$(() => {
  const box = win.document.getElementById('graph-diskusage');
  check('the disk usage call was made', true, asked.some((url) => /sub=diskusage/.test(url)));
  check('the error and the title of a node show as text',
    [0, raw + raw], [box.querySelectorAll('img').length, box.textContent]);
  finish();
});
NODEEOF
