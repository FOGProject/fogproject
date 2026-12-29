#!/bin/bash
#
# The Release Reservation button of the temporary firmware hosts (#3146).
#
#   tests/firmware-maintenance-release.test.sh
#
# The button was the submit of a form. disableFormDefaults() in fog.common.js
# stops the submit of every form, so it sent nothing. This runs the page's
# script with the real jQuery, DataTables, Bootstrap and fog.common.js, and only
# the server is a stand-in: the button opens the dialog and sends nothing, the
# confirm sends one POST with the ID of each selected host, and the list is read
# again after the last answer.
# tests/server-list-tables.test.sh runs the same on the markup of the page, with
# the hints and the messages.
#
# Needs node and jsdom, which is found as in tests/lib/find-jsdom.js. With one of
# them missing the test FAILS if CI is set, and prints SKIP otherwise.
#
# Exit status 0 = pass or skip, 1 = fail.

cd "$(dirname "$0")/.." || exit 1

command -v node >/dev/null 2>&1 || {
    [ -z "${CI:-}" ] || { echo "FAIL: node is not installed"; exit 1; }
    echo "SKIP: node is not installed"
    exit 0
}

node - <<'NODEEOF'
const fs = require('fs');
const { open, check, settle, finish } = require('./tests/lib/fog-page.js');
const js = 'packages/web/management/js/';
const row = (id) => '<tr data-id="' + id + '" data-mac="02:00:00:00:02:' + id + '"><td>' + id + '</td></tr>';
const list = (...ids) => '<div id="maintenanceHosts"><table id="maintenanceHostsTable" data-fog-list data-fog-select>'
  + '<thead><tr><th>Host ID</th></tr></thead><tbody>' + ids.map(row).join('') + '</tbody></table>'
  + '<div class="btn-actionbox" data-select-hint="x"><button type="button" id="maintenanceRelease" disabled>R</button></div></div>';

(async () => {
  const win = open(list(41, 42, 43)
    + '<div class="modal fade" id="maintenanceReleaseModal" tabindex="-1"><div class="modal-dialog"><ul id="maintenanceReleaseMacs"></ul>'
    + '<button type="button" id="cancel" data-bs-dismiss="modal">C</button>'
    + '<button type="button" id="confirmMaintenanceRelease" data-run-title="T" data-run-done="%d released" data-no-answer="none">R</button>'
    + '</div></div>', { tables: true });
  const $ = win.$;
  const sent = [];
  const notes = [];
  ['bootstrap5.bundle.min.js', 'fog/bootstrap-jquery-shim.js'].forEach((file) => win.eval(fs.readFileSync(js + file, 'utf8')));
  win.Pace.track = (work) => work();
  win.fogPrefFetch = (key, done) => { win.setTimeout(() => done(null, ''), 1); };
  win.fogPrefStore = () => {};
  $.notify = (title, text) => { notes.push(text); };
  $.ajaxTransport('+*', (options) => ({
    send: (headers, complete) => {
      sent.push({
        type: options.type,
        url: options.url,
        asked: headers['X-Requested-With'],
        id: new URLSearchParams(options.data || '').get('maintenanceHostID'),
        reply: (status, answer) => (typeof answer === 'string'
          ? complete(status, 'x', { text: answer }, 'Content-Type: text/html')
          : complete(status, 'x', { text: JSON.stringify(answer) }, 'Content-Type: application/json')),
      });
    },
    abort: () => {},
  }));
  // A table takes a selection only when its saved layout is here.
  const ready = async () => {
    await settle(win);
    for (let i = 0; i < 500 && !$('#maintenanceHostsTable').DataTable().ready(); i++) {
      await new Promise((done) => { setTimeout(done, 10); });
    }
  };
  win.fogStartLists();
  await ready();
  win.eval(fs.readFileSync(js + 'fog/host/fog.host.firmwareMaintenance.js', 'utf8'));

  const click = async (sel) => { $(sel)[0].click(); await settle(win); };
  const pick = (...ids) => ids.forEach((id) => { $('tr[data-id="' + id + '"] td')[0].click(); });
  const isOff = (sel) => $(sel).prop('disabled');
  const isOpen = () => $('#maintenanceReleaseModal').hasClass('show');
  const macs = () => $('#maintenanceReleaseMacs li').toArray().map((item) => item.textContent);
  const last = () => sent[sent.length - 1];
  const posts = () => sent.filter((request) => request.type === 'POST').map((request) => request.id);

  check('the button is off with no selected host', true, isOff('#maintenanceRelease'));
  pick(41, 42);
  check('and on with one or more', false, isOff('#maintenanceRelease'));
  await click('#maintenanceRelease');
  check('the button opens the dialog with each MAC and sends nothing', [true, ['02:00:00:00:02:41', '02:00:00:00:02:42'], 0],
    [isOpen(), macs(), sent.length]);
  await click('#cancel');
  check('Cancel sends nothing', [false, 0], [isOpen(), sent.length]);

  await click('#maintenanceRelease');
  await click('#confirmMaintenanceRelease');
  check('the confirm sends one POST with the first host ID', [['41'], true],
    [posts(), /node=host&sub=firmwareMaintenance(&|$)/.test(last().url)]);
  check('both buttons are off while the requests run', [true, true], [isOff('#confirmMaintenanceRelease'), isOff('#maintenanceRelease')]);
  last().reply(409, { error: 'live task' });
  await settle(win);
  check('after a refusal the next host is sent, and the dialog stays', [['41', '42'], true], [posts(), isOpen()]);
  last().reply(200, { msg: 'x' });
  await settle(win);
  check('after the last answer the dialog closes, with one message', [false, ['1 released\n02:00:00:00:02:41: live task']], [isOpen(), notes]);
  check('and the list is read again, once, as a page without the shell', [3, 'GET', 'AjaxPageLink', true],
    [sent.length, last().type, last().asked, /contentOnly=true/.test(last().url)]);
  last().reply(200, '<p>other</p>' + list(41, 43));
  await ready();
  check('the new list is a table, and its button waits for a selection', [true, 1, ['41', '43'], true],
    [$.fn.dataTable.isDataTable('#maintenanceHostsTable'), $('.dt-container').length,
      $('#maintenanceHostsTable tbody td').toArray().map((cell) => cell.textContent), isOff('#maintenanceRelease')]);

  pick(41, 43);
  await click('#maintenanceRelease');
  check('the dialog works again', [true, ['02:00:00:00:02:41', '02:00:00:00:02:43'], false], [isOpen(), macs(), isOff('#confirmMaintenanceRelease')]);
  await click('#confirmMaintenanceRelease');
  await click('#cancel');
  last().reply(200, { msg: 'x' });
  await settle(win);
  check('Cancel during the run stops the host that is not sent', [['41', '42', '41'], 'GET'], [posts(), last().type]);
  finish();
})();
NODEEOF
