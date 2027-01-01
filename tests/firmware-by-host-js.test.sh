#!/bin/bash
#
# The By host table of the Firmware page in the browser (#4128).
#
# A button in a row opens the devices of its host in a dialog, read when it is
# opened. The risks: a device name from a computer on the network runs as
# markup, a late answer fills the dialog of another host or a dialog that was
# closed, the script and the headers that PHP draws do not have the same
# columns, and the search box matches the two counts.
#
# Everything runs in both view modes (FOG_TABLE_SCROLL_MODE): infinite and
# paged (#4299).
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

STATUS=0
for MODE in infinite paged; do
echo "== $MODE"
node - "$ROOT" "$JSDIR" "$PAGE" "$MODE" <<'NODEEOF' || STATUS=1
const fs = require('fs');
const path = require('path');
const [ROOT, JSDIR, PAGE, MODE] = process.argv.slice(2);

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

const dom = new jsdom.JSDOM('<!doctype html><body><input type="hidden" id="scrollMode" value="' + MODE + '">'
  + fs.readFileSync(PAGE, 'utf8') + '</body>', {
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
run('fog/bootstrap-jquery-shim.js');
run('moment.min.js');
run('datatables.min.js');
run('dataTables.dateTime.min.js');
run('fog/fog.common.js');
const $ = win.$;

// ------------------------------------------------------------- the server
const evil = '<script>alert(1)</script>';
// A layout of the 14 columns before the BIOS columns (#4478): two of them
// moved, one hidden, and sorted by Updates.
const oldLayout = {
  time: Date.now(), start: 0, length: 25, order: [[5, 'desc']], fogOrder: [['updates', 'desc']],
  columns: Array.from({length: 14}, function(x, i) { return {visible: i < 8 && i !== 1}; }),
  colReorder: [0, 2, 1, 3, 5, 4, 6, 7, 8, 9, 10, 11, 12, 13]
};
const hosts = [
  {id: 12, hostID: 12, host: 'alpha "a" ' + evil, manufacturer: 'Dell', model: 'M', hardwareModel: 'Q',
    biosVendor: 'LENOVO', biosVersion: '<b>F1</b>', biosDate: '2022-03-14', devices: 2, updates: 1, updatesText: '1 update offered', date: '2026-12-01 10:00:00',
    date__display: 'Dec 1, 10 AM', policy: 'p'},
  {id: 15, hostID: 15, host: 'delta', manufacturer: '(blank)', model: '(blank)', hardwareModel: '',
    biosVendor: '', biosVersion: '', biosDate: '', devices: 0, updates: 0, updatesText: 'No firmware report', date: null, policy: 'p'},
  {id: 20, hostID: 20, host: 'echo', manufacturer: 'HP', model: 'E', hardwareModel: '',
    biosVendor: '', biosVersion: '', biosDate: 'unknown', devices: 1, updates: 0, updatesText: 'Up to date', date: '2026-12-01 10:00:00',
    date__display: 'Dec 1, 10 AM', policy: 'p'}
];
const types = {host: 'string', manufacturer: 'string', model: 'string', hardwareModel: 'string',
  biosVendor: 'string', biosVersion: 'string', biosDate: 'string', devices: 'num', updates: 'num', updatesText: false, date: 'date', policy: 'string',
  device: 'string', vendor: 'string', installed: 'string', offered: 'string'};
const devices = [
  {device: evil, hostID: 12, deviceID: 'a'.repeat(40),
    vendor: '<b>v</b>', installed: '1.0', offered: '1.1', decision: 'approved', status: '<b>Discovery</b>',
    date: '2026-12-01 10:00:00', date__display: 'Dec 1, 10 AM'},
  {device: 'TPM', vendor: 'Infineon', installed: '7.1', offered: '', decision: '', status: 'Discovery unknown',
    date: '2026-12-01 10:00:00', date__display: 'Dec 1, 10 AM'}
];
// Every list request, and the reads of one host that wait for an answer.
const lists = [], opened = [], asked = [];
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
      if (/system\/userpref\/dt\.firmware\.list\.firmware-by-host$/.test(opts.url) && 'GET' === opts.type.toUpperCase()) {
        asked.push(opts.url);
        answer = {value: JSON.stringify(oldLayout)};
      }
      if ('getFirmwareList' === sub) {
        answer = {data: [], readiness: '', offline: false};
      } else if ('getFirmwareHistory' === sub) {
        answer = {draw: +sent.get('draw'), recordsTotal: 0, recordsFiltered: 0, data: []};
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
  check('the card has three tabs, By host first and open',
    $('.nav-tabs .nav-link').map(function() { return $(this).attr('href'); }).get().join()
      === '#firmware-tab-by-host,#firmware-tab-devices,#firmware-tab-history'
    && $('#firmware-tab-by-host.active.show #firmware-by-host').length === 1
    && $('#firmware-tab-devices:not(.active) #firmware-hosts').length === 1);
  check('the checkbox is above the tabs, one time',
    $('#firmware-offered-only').length === 1 && $('.tab-pane #firmware-offered-only').length === 0);
  check('the four search columns have a hidden header', hiddenDrawn.join() === 'Device,Vendor,Installed,Offered',
    hiddenDrawn.join());

  run('fog/firmware/fog.firmware.list.js');
  await until(function() { return $('.firmware-by-host-open').length > 0 && of('getHostDeviceList').length > 0; });
  const table = $('#firmware-by-host').DataTable();
  const first = of('getHostFirmwareList')[0].sent, cols = columns(first);
  check('PHP draws one header for each column of the script', drawn.length === cols.length,
    drawn.length + ' headers, ' + cols.length + ' columns');
  check('in the same order', cols.map(function(c) { return c.data; }).join()
    === 'host,manufacturer,model,hardwareModel,biosVendor,biosVersion,biosDate,devices,updates,date,policy,device,vendor,installed,offered,otherTag1,otherTag2'
    && drawn.slice(0, 15).join()
    === 'Host,Manufacturer,Model,Hardware model,BIOS vendor,BIOS version,BIOS date,Devices,Updates,Reported,Firmware policy,Device,Vendor,Installed,Offered',
    drawn.join());
  check('the All devices table keeps its columns',
    columns(of('getHostDeviceList')[0].sent).map(function(c) { return c.data; }).join()
      === 'host,manufacturer,model,hardwareModel,device,vendor,installed,offered,decision,status,date,policy,otherTag1,otherTag2'
    && allDrawn.length === 14);

  const shown = function() {
    return $('#firmware-by-host thead tr:first th').map(function() { return $(this).text(); }).get().join();
  };
  check('the device columns and BIOS vendor are not shown', shown()
    === 'Host,Manufacturer,Model,Hardware model,BIOS version,BIOS date,Devices,Updates,Reported,Firmware policy', shown());
  const offered = table.columns(':not(.noVis)').dataSrc().toArray();
  check('Column Visibility offers neither the host nor the device columns',
    ['host', 'device', 'vendor', 'installed', 'offered'].every(function(k) { return offered.indexOf(k) < 0; })
      && offered.indexOf('devices') >= 0, offered.join());
  check('and it lists BIOS vendor, which is hidden at first',
    offered.indexOf('biosVendor') >= 0 && !table.column(4).visible());
  check('a saved layout of the old 14 columns is read, and dropped',
    asked.length === 1 && table.state.loaded() === null
      && JSON.stringify(table.order()) === '[[0,"asc"]]' && first.get('order[0][column]') === '0'
      && first.get('order[0][dir]') === 'asc', asked.length + ' ' + JSON.stringify(table.order()));
  const setup = table.settings()[0];
  check('Responsive is off, and Scroller is on only in infinite mode',
    !setup._responsive && !!setup.oScroller === ('infinite' === MODE));
  const around = $(table.table().container());
  check('both lists keep their start height, below the releases card',
    ['#firmware-by-host', '#firmware-hosts'].every(function(id) {
      return $.fn.dataTable.isDataTable(id) && $(id).DataTable().init().scrollFixed === true;
    }));
  check('the page bar and the entries per page are there only in paged mode',
    [around.find('.dt-paging').length, around.find('.dt-length').length].join()
      === ('paged' === MODE ? '1,1' : '0,0'));
  check('the saved layout and the column drag are on', setup.oFeatures.bStateSave && !!setup._colReorder);
  check('the search box can match a device column, which cannot be sorted',
    cols.slice(11, 15).every(function(c) {
      return c.searchable === 'true' && c.orderable === 'false' && c.globalSearch !== 'false';
    }));

  // ------------------------------------------------------------- the rows
  const row = function(i) { return $('#firmware-by-host > tbody > tr').eq(i); };
  const button = function(i) { return row(i).find('button'); };
  check('only a host with devices has the button', button(0).length === 1 && button(1).length === 0
    && button(2).length === 1);
  check('it is a button that opens a dialog, with the host in its name',
    button(0).is('button[type="button"][aria-haspopup="dialog"]:not([aria-expanded])')
      && button(0).attr('aria-label') === 'Devices of ' + hosts[0].host, button(0).attr('aria-label'));
  // Infinite scroll needs one height for all rows: no padding, no border and
  // no line box of its own.
  check('its classes add no height to the row',
    ['btn', 'btn-sm', 'btn-link', 'p-0', 'border-0', 'lh-1', 'align-top', 'me-2'].every(function(name) {
      return button(0).hasClass(name);
    }), button(0).attr('class'));
  check('and its icon is a list', button(0).children('i.fas.fa-list[aria-hidden="true"]').length === 1);
  check('the host name links to its Firmware tab',
    row(1).find('a').attr('href') === '?node=host&sub=edit&id=15#host-firmware');
  const cells = function(i) {
    return row(i).children().slice(1).map(function() { return $(this).text(); }).get().join('|');
  };
  check('each value is under its own title', cells(0)
    === 'Dell|M|Q|<b>F1</b>|2022-03-14|2|1 update offered|Dec 1, 10 AM|p', cells(0));
  check('a BIOS version with markup is text', row(0).children().eq(4).children().length === 0
    && row(0).children().eq(4).text() === '<b>F1</b>', row(0).children().eq(4).html());
  check('Updates shows the text of the server', row(0).children().eq(7).text() === '1 update offered'
    && row(1).children().eq(7).text() === 'No firmware report');
  check('Reported shows the format of the viewer, and nothing without a report',
    row(0).children().eq(8).text() === 'Dec 1, 10 AM' && row(1).children().eq(8).text() === '',
    row(0).children().eq(8).text());

  // ------------------------------------------------------------- open, close
  const modal = $('#firmware-by-host-modal'), body = $('#firmware-by-host-devices');
  const title = function() { return $('#firmware-by-host-title').text(); };
  // Bootstrap fades a dialog in and out.
  const shownNow = function() { return modal.hasClass('show') && !win.bootstrap.Modal.getInstance(modal[0])._isTransitioning; };
  const isOpen = async function() { await until(shownNow); return shownNow(); };
  const gone = function() { return modal.css('display') === 'none'; };
  const close = async function() { $('#firmware-by-host-close')[0].click(); await until(gone); return gone(); };
  check('the page has one large dialog, closed, with a Close button on the left',
    modal.length === 1 && modal.find('.modal-dialog.modal-lg').length === 1 && gone()
      && $('#firmware-by-host-close').is('.btn.btn-outline-secondary.float-start'));
  check('its table scrolls sideways on a narrow screen', body.is('.modal-body .table-responsive'));
  button(0).trigger('click');
  check('the click opens the dialog with a loading text', await isOpen() && body.text() === 'Loading...', body.text());
  check('the title has the host name, as text', title() === 'Devices of ' + hosts[0].host
    && modal.find('.modal-title').children().length === 0, title());
  check('no row opens below the host', $('#firmware-by-host > tbody > tr').length === hosts.length);
  check('it posts the host, once', opened.length === 1 && opened[0].type === 'POST'
    && opened[0].sent.toString() === 'hostID=12', opened.length && opened[0].sent.toString());
  opened[0].reply(200, {data: devices});
  await until(function() { return body.find('table').length > 0; });
  check('the devices are one row each', body.find('tbody tr').length === 2);
  check('under the device, status and history headings',
    body.find('th').map(function() { return $(this).text(); }).get().join()
      === 'Device,Vendor,Installed,Offered,Decision,Status,Reported,Update history');
  check('with the values of the server', body.find('tbody tr').last().children().map(function() {
    return $(this).text();
  }).get().join('|') === 'TPM|Infineon|7.1|||Discovery unknown|Dec 1, 10 AM|');
  check('a device name with markup is text',
    body.find('tbody td').first().text() === evil && body.find('script, b').length === 0);
  check('the date is in the format of the viewer', body.find('tbody tr').first().find('td').eq(6).text()
    === 'Dec 1, 10 AM');
  check('the status is escaped and the history link selects the component',
    body.find('tbody tr').first().find('td').eq(5).text() === '<b>Discovery</b>'
    && body.find('tbody a').attr('href')
      === '?node=firmware&historyHost=12&historyDevice=' + 'a'.repeat(40) + '#firmware-tab-history');
  check('a host name with markup is text', $('#firmware-by-host script').length === 0);
  check('Close closes it', await close());

  // ------------------------------------------------------------- late answers
  const one = function(name) { return [{device: name, vendor: '', installed: '', offered: '', decision: '', date: ''}]; };
  const names = function() {
    return body.find('tbody tr').map(function() { return $(this).children().first().text(); }).get().join();
  };
  button(0).trigger('click');
  button(2).trigger('click');
  check('a quick click on a second host shows the title of the second one', await isOpen()
    && title() === 'Devices of echo' && opened.length === 3 && opened[2].sent.toString() === 'hostID=20', title());
  opened[1].reply(200, {data: devices});
  await pause(20);
  check('the answer for the first host is ignored', body.text() === 'Loading...', body.text());
  opened[2].reply(200, {data: one('of echo')});
  await until(function() { return names() !== ''; });
  check('and the second one shows its own devices', names() === 'of echo', names());
  await close();

  button(0).trigger('click');
  await isOpen();
  await close();
  opened[3].reply(200, {data: devices});
  await pause(20);
  check('an answer after the dialog closed is ignored', gone() && body.find('table').length === 0, body.text());
  button(0).trigger('click');
  await isOpen();
  await close();
  button(0).trigger('click');
  check('opening the same host again reads again', await isOpen() && opened.length === 6 && body.text() === 'Loading...');
  opened[5].reply(200, {data: one('newest')});
  await until(function() { return names() !== ''; });
  opened[4].reply(200, {data: one('late')});
  await pause(20);
  check('an older answer that comes last is ignored', names() === 'newest', names());
  await close();
  button(0).trigger('click');
  await isOpen();
  await close();
  button(0).trigger('click');
  await isOpen();
  opened[6].reply(500, {error: 'x'});
  await pause(20);
  check('and so is an older failure', body.text() === 'Loading...', body.text());
  opened[7].reply(200, {data: []});
  await until(function() { return body.text() !== 'Loading...'; });
  check('a host with no devices says so', body.text() === 'No firmware report', body.text());
  await close();

  // ------------------------------------------------------------- failures
  const failure = 'The devices of this host could not be read.';
  button(0).trigger('click');
  await isOpen();
  opened[8].reply(500, {error: 'x'});
  await until(function() { return body.text() !== 'Loading...'; });
  check('a read that fails shows an error text', body.children('.text-danger').text() === failure, body.text());
  await close();
  button(0).trigger('click');
  await isOpen();
  opened[9].reply(200, {});
  await until(function() { return body.text() !== 'Loading...'; });
  check('so does an answer with no list', body.text() === failure, body.text());
  await close();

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
done
exit $STATUS
