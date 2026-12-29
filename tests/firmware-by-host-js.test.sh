#!/bin/bash
#
# The By host table of the Firmware page in the browser (#4128).
#
# A row opens the devices of its host as a child row, read when it is opened.
# The risks: a device name from a computer on the network runs as markup, a
# late answer fills a row that is closed or gone, the script and the headers
# that PHP draws do not have the same columns, and the search box matches the
# two counts.
#
# This EXECUTES fog.firmware.list.js and the whole of fog.common.js on a real
# DOM (jsdom), with the real jQuery, DataTables and Bootstrap, on the HTML that
# FirmwareManagement::index() draws. Only the server is a stand-in.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node, php or jsdom missing the test FAILS if CI is
# set, and prints SKIP otherwise.
#
# Usage: bash tests/firmware-by-host-js.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
JSDIR="$ROOT/packages/web/management/js"

missing() {
    if [ -n "${CI:-}" ]; then
        echo "FAIL: $1"
        exit 1
    fi
    echo "SKIP: $1"
    exit 0
}

command -v node >/dev/null 2>&1 || missing "node is not installed"
command -v php >/dev/null 2>&1 || missing "php is not installed"

PAGE="$(mktemp)"
ERRORS="$(mktemp)"
trap 'rm -f "$PAGE" "$ERRORS"' EXIT

FOG_TEST_ROOT="$ROOT" php >"$PAGE" 2>"$ERRORS" <<'PHPEOF'
<?php
require_once getenv('FOG_TEST_ROOT') . '/tests/lib/fog-test-harness.php';
FogTestHarness::boot('firmware-by-host-js');
FogTestHarness::fakeDb();
$user = (new \FOG\Items\User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic('Authorization', '_permCache', [3 => ['host.view']]);
$GLOBALS['node'] = 'firmware';
$GLOBALS['sub'] = 'list';
$page = (new \ReflectionClass(\FOG\Pages\FirmwareManagement::class))->newInstanceWithoutConstructor();
ob_start();
$page->index();
$html = ob_get_clean();
while (ob_get_level()) {
    ob_end_clean();
}
echo $html;
PHPEOF

grep -q 'id="firmware-hosts"' "$PAGE" || {
    echo "FAIL: FirmwareManagement::index() drew no page"
    cat "$ERRORS"
    exit 1
}

node - "$ROOT" "$JSDIR" "$PAGE" <<'NODEEOF'
const fs = require('fs');
const path = require('path');
const [ROOT, JSDIR, PAGE] = process.argv.slice(2);

const jsdom = require(ROOT + '/tests/lib/find-jsdom.js')(ROOT);
if (!jsdom) {
  console.log((process.env.CI ? 'FAIL' : 'SKIP') + ': jsdom is not installed');
  process.exit(process.env.CI ? 1 : 0);
}

let failures = 0;
function check(name, cond, got) {
  if (cond) {
    console.log('ok  ' + name);
  } else {
    console.log('FAIL: ' + name + (got === undefined ? '' : ' (got ' + got + ')'));
    failures++;
  }
}

const dom = new jsdom.JSDOM('<!doctype html><body>' + fs.readFileSync(PAGE, 'utf8') + '</body>', {
  runScripts: 'outside-only',
  pretendToBeVisual: true,
  url: 'https://fog.example/fog/management/index.php?node=firmware&sub=list'
});
const win = dom.window;
const run = function(rel) {
  win.eval(fs.readFileSync(path.join(JSDIR, rel), 'utf8'));
};
win.Pace = {track: function(fn) { fn(); }, ignore: function(fn) { fn(); }};
run('jquery.min.js');
run('bootstrap5.bundle.min.js');
run('moment.min.js');
run('datatables.min.js');
run('dataTables.dateTime.min.js');
run('fog/fog.common.js');
const $ = win.$;

// ------------------------------------------------------------- the server
const evil = '<script>alert(1)</script>';
const hosts = [
  {id: 12, hostID: 12, host: 'alpha "a" ' + evil, manufacturer: 'Dell', model: 'M', hardwareModel: 'Q',
    devices: 2, updates: 1, updatesText: '1 update offered', date: '2026-12-01 10:00:00',
    date__display: 'Dec 1, 10 AM', policy: 'p'},
  {id: 15, hostID: 15, host: 'delta', manufacturer: '(blank)', model: '(blank)', hardwareModel: '',
    devices: 0, updates: 0, updatesText: 'No firmware report', date: null, policy: 'p'}
];
const types = {host: 'string', manufacturer: 'string', model: 'string', hardwareModel: 'string',
  devices: 'num', updates: 'num', updatesText: false, date: 'date', policy: 'string',
  device: 'string', vendor: 'string', installed: 'string', offered: 'string'};
const devices = [
  {device: evil, vendor: '<b>v</b>', installed: '1.0', offered: '1.1', decision: 'approved',
    date: '2026-12-01 10:00:00', date__display: 'Dec 1, 10 AM'},
  {device: 'TPM', vendor: 'Infineon', installed: '7.1', offered: '', decision: '',
    date: '2026-12-01 10:00:00', date__display: 'Dec 1, 10 AM'}
];
// Every list request, and the reads of one host that wait for an answer.
const lists = [], opened = [];
$.ajaxTransport('+*', function(opts) {
  return {
    send: function(headers, complete) {
      const reply = function(status, answer) {
        complete(status, 'x', {text: JSON.stringify(answer)}, 'Content-Type: application/json');
      };
      const sent = new URLSearchParams(typeof opts.data === 'string' ? opts.data : '');
      const sub = (/sub=(\w+)/.exec(opts.url) || [])[1];
      if ('getHostDeviceList' === sub && !sent.has('draw')) {
        opened.push({type: opts.type.toUpperCase(), sent: sent, reply: reply});
        return;
      }
      let answer = {};
      if ('getFirmwareList' === sub) {
        answer = {data: [], readiness: '', offline: false};
      } else if ('getHostFirmwareList' === sub || 'getHostDeviceList' === sub) {
        lists.push({sub: sub, sent: sent});
        const data = 'getHostFirmwareList' === sub ? hosts : [];
        answer = {draw: +sent.get('draw'), recordsTotal: data.length, recordsFiltered: data.length,
          data: data, _searchtypes: types};
      }
      win.setTimeout(function() { reply(200, answer); }, 1);
    },
    abort: function() {}
  };
});
const of = function(sub) { return lists.filter(function(r) { return r.sub === sub; }); };
// The columns of a request, as {data: {field: value}}.
const columns = function(sent) {
  const out = [];
  for (let i = 0; sent.has('columns[' + i + '][data]'); i++) {
    out.push({
      data: sent.get('columns[' + i + '][data]'),
      orderable: sent.get('columns[' + i + '][orderable]'),
      searchable: sent.get('columns[' + i + '][searchable]'),
      globalSearch: sent.get('columns[' + i + '][globalSearch]')
    });
  }
  return out;
};
const pause = function(ms) {
  return new Promise(function(done) { win.setTimeout(done, ms); });
};
// Waits for a condition, 5 seconds at most.
const until = async function(cond) {
  for (let i = 0; i < 500 && !cond(); i++) {
    await pause(10);
  }
};

(async function() {
  // ------------------------------------------------------------- the page
  const head = function(id) {
    return $('#' + id + ' thead th').map(function() { return $(this).text(); }).get();
  };
  const drawn = head('firmware-by-host');
  const hiddenDrawn = $('#firmware-by-host thead th.noVis').map(function() { return $(this).text(); }).get();
  const allDrawn = head('firmware-hosts');
  check('the card has two tabs, By host first and open',
    $('.nav-tabs .nav-link').map(function() { return $(this).attr('href'); }).get().join()
      === '#firmware-tab-by-host,#firmware-tab-devices'
    && $('#firmware-tab-by-host.active.show #firmware-by-host').length === 1
    && $('#firmware-tab-devices:not(.active) #firmware-hosts').length === 1);
  check('the checkbox is above the tabs, one time',
    $('#firmware-offered-only').length === 1 && $('.tab-pane #firmware-offered-only').length === 0);
  check('the four search columns have a hidden header', hiddenDrawn.join() === 'Device,Vendor,Installed,Offered',
    hiddenDrawn.join());

  run('fog/firmware/fog.firmware.list.js');
  await until(function() { return $('.firmware-by-host-toggle').length > 0 && of('getHostDeviceList').length > 0; });
  const table = $('#firmware-by-host').DataTable();
  const first = of('getHostFirmwareList')[0].sent, cols = columns(first);
  check('PHP draws one header for each column of the script', drawn.length === cols.length,
    drawn.length + ' headers, ' + cols.length + ' columns');
  check('in the same order', cols.map(function(c) { return c.data; }).join()
    === 'host,manufacturer,model,hardwareModel,devices,updates,date,policy,device,vendor,installed,offered,otherTag1,otherTag2'
    && drawn.slice(0, 12).join()
    === 'Host,Manufacturer,Model,Hardware model,Devices,Updates,Reported,Firmware policy,Device,Vendor,Installed,Offered',
    drawn.join());
  check('the All devices table keeps its columns',
    columns(of('getHostDeviceList')[0].sent).map(function(c) { return c.data; }).join()
      === 'host,manufacturer,model,hardwareModel,device,vendor,installed,offered,decision,date,policy,otherTag1,otherTag2'
    && allDrawn.length === 13);

  const shown = function() {
    return $('#firmware-by-host thead tr:first th').map(function() { return $(this).text(); }).get().join();
  };
  check('the device columns are not shown', shown()
    === 'Host,Manufacturer,Model,Hardware model,Devices,Updates,Reported,Firmware policy', shown());
  const offered = table.columns(':not(.noVis)').dataSrc().toArray();
  check('Column Visibility offers neither the host nor the device columns',
    ['host', 'device', 'vendor', 'installed', 'offered'].every(function(k) { return offered.indexOf(k) < 0; })
      && offered.indexOf('devices') >= 0, offered.join());
  const setup = table.settings()[0];
  check('Responsive and Scroller, which would take the child row, are off',
    !setup._responsive && !setup.oScroller);
  check('the saved layout and the column drag are on', setup.oFeatures.bStateSave && !!setup._colReorder);
  check('the search box can match a device column, which cannot be sorted',
    cols.slice(8, 12).every(function(c) {
      return c.searchable === 'true' && c.orderable === 'false' && c.globalSearch !== 'false';
    }));

  // ------------------------------------------------------------- the rows
  // DataTables marks a child row with data-dt-row.
  const row = function(i) { return $('#firmware-by-host > tbody > tr:not([data-dt-row])').eq(i); };
  const button = function() { return $('#firmware-by-host .firmware-by-host-toggle'); };
  const child = function() { return $('#firmware-by-host tbody tr[data-dt-row]'); };
  check('only a host with devices has the button', button().length === 1 && row(0).find(button()).length === 1);
  check('it is a button with a name, and closed',
    button().is('button[type="button"]') && button().attr('aria-expanded') === 'false'
      && button().attr('aria-label') === 'Devices of ' + hosts[0].host, button().attr('aria-label'));
  check('the host name links to its Firmware tab',
    row(1).find('a').attr('href') === '?node=host&sub=edit&id=15#host-firmware');
  check('Updates shows the text of the server', row(0).children().eq(5).text() === '1 update offered'
    && row(1).children().eq(5).text() === 'No firmware report');
  check('Reported shows the format of the viewer, and nothing without a report',
    row(0).children().eq(6).text() === 'Dec 1, 10 AM' && row(1).children().eq(6).text() === '',
    row(0).children().eq(6).text());

  // ------------------------------------------------------------- open, close
  button().trigger('click');
  check('the click opens a row with a loading text', child().length === 1 && child().text() === 'Loading...',
    child().text());
  check('and says so', button().attr('aria-expanded') === 'true');
  check('it posts the host, once', opened.length === 1 && opened[0].type === 'POST'
    && opened[0].sent.toString() === 'hostID=12', opened.length && opened[0].sent.toString());
  opened[0].reply(200, {data: devices});
  await until(function() { return child().find('table').length > 0; });
  check('the devices are one row each', child().find('tbody tr').length === 2);
  check('under six headings',
    child().find('th').map(function() { return $(this).text(); }).get().join()
      === 'Device,Vendor,Installed,Offered,Decision,Reported');
  check('a device name with markup is text',
    child().find('tbody td').first().text() === evil && child().find('script, b').length === 0);
  check('the date is in the format of the viewer', child().find('tbody tr').first().find('td').last().text()
    === 'Dec 1, 10 AM');
  check('a host name with markup is text', $('#firmware-by-host script').length === 0);
  button().trigger('click');
  check('a second click closes the row', child().length === 0 && button().attr('aria-expanded') === 'false');

  // ------------------------------------------------------------- late answers
  button().trigger('click');
  button().trigger('click');
  opened[1].reply(200, {data: devices});
  await pause(20);
  check('an answer after the row closed is ignored', child().length === 0);
  button().trigger('click');
  check('opening it again reads again', opened.length === 3 && child().text() === 'Loading...');
  opened[1].reply(200, {data: devices});
  await pause(20);
  const before = of('getHostFirmwareList').length;
  table.draw();
  await until(function() { return of('getHostFirmwareList').length > before && child().length === 0; });
  await pause(20);
  opened[2].reply(200, {data: devices});
  await pause(20);
  check('a redraw closes the open row, and its answer is ignored',
    child().length === 0 && button().attr('aria-expanded') === 'false');

  // ------------------------------------------------------------- failures
  const failure = 'The devices of this host could not be read.';
  button().trigger('click');
  opened[3].reply(500, {error: 'x'});
  await until(function() { return child().text() !== 'Loading...'; });
  check('a read that fails shows an error text', child().text() === failure, child().text());
  button().trigger('click');
  button().trigger('click');
  opened[4].reply(200, {});
  await until(function() { return child().text() !== 'Loading...'; });
  check('so does an answer with no list', child().text() === failure, child().text());
  button().trigger('click');

  // ------------------------------------------------------------- the checkbox
  lists.length = 0;
  $('#firmware-offered-only').prop('checked', true).trigger('change');
  await until(function() { return of('getHostFirmwareList').length && of('getHostDeviceList').length; });
  check('the checkbox redraws both tables with the filter',
    ['getHostFirmwareList', 'getHostDeviceList'].every(function(sub) {
      return of(sub).length > 0 && of(sub).every(function(r) { return r.sent.get('offeredOnly') === 'true'; });
    }));
  table.search('2').draw();
  await pause(50);
  check('every request keeps the two counts out of the search box',
    of('getHostFirmwareList').concat({sent: first}).every(function(r) {
      return columns(r.sent).every(function(c) {
        return ('devices' === c.data || 'updates' === c.data || /^otherTag/.test(c.data))
          === ('false' === c.globalSearch);
      });
    }));

  if (failures) {
    console.log('FAIL (' + failures + ')');
    process.exit(1);
  }
  console.log('ok  all checks passed');
  process.exit(0);
}()).catch(function(e) {
  console.log('FAIL: ' + (e && e.stack || e));
  process.exit(1);
});
NODEEOF
