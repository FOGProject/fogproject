#!/bin/bash
#
# The firmware minimums on the General tab of a hardware model in the browser
# (#4208).
#
# This EXECUTES fog.hardwaremodel.edit.js with the real fog.common.js, jQuery,
# DataTables and Bootstrap on a DOM (jsdom), on the General tab that
# HardwareModelManagement draws. Only the server is a stand-in. It checks that:
#  - the table loads its rows from getMinimumList, and a value with a tag is text;
#  - the minimum version sorts by its parts as numbers;
#  - Edit selected is on for exactly one ticked row;
#  - Add, Edit and Remove load the table again and not the page, so the text in
#    the General form stays;
#  - a refusal keeps the dialog with its text and shows the reason;
#  - a chosen device fills in the GUID that has a minimum, also one that was
#    added a moment ago;
#  - Edit cannot change the GUID, and Add after Edit is empty again;
#  - Remove selected posts one row at a time and goes on after a refusal;
#  - a request with no answer, Esc and Cancel each end the run;
#  - a user with one of the two permissions gets the rows and nothing else.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node, php or jsdom missing the test FAILS if CI is
# set, and prints SKIP otherwise.
#
# Usage: bash tests/hardware-model-minimums-tab.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u

ROOT="$(cd "$(dirname "$0")/.." && pwd)"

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

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT

FOG_TEST_ROOT="$ROOT" php >"$WORK/pages.json" 2>"$WORK/errors" <<'PHPEOF'
<?php
require_once getenv('FOG_TEST_ROOT') . '/tests/lib/fog-test-harness.php';
FogTestHarness::boot('hardware-model-minimums-tab');
$db = FogTestHarness::fakeDb();
// What computers of the model reported: one device with two GUIDs, and one
// with a tag in its name.
$db->pdo = new class extends FogFakePdo {
    public function prepare($sql)
    {
        if (false === strpos($sql, 'FROM `hostFirmware`')) {
            return parent::prepare($sql);
        }
        return new FogFakeStatement([
            [
                'name' => 'Dock',
                'guids' => "aaaaaaaa-1111-2222-aaaa-123456789abc\nbbbbbbbb-1111-2222-aaaa-123456789abc",
                'version' => '1.2.0', 'versionFormat' => 'triplet'
            ],
            [
                'name' => 'Disk <b>two</b>', 'guids' => 'cccccccc-1111-2222-aaaa-123456789abc',
                'version' => '3.4', 'versionFormat' => 'pair'
            ]
        ], $this->bindLog, $sql);
    }
};
$db->pdo->rowCount = 0;
$user = (new \FOG\Items\User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_registry', null);
$GLOBALS['node'] = 'hardwaremodel';
$GLOBALS['sub'] = 'edit';
$ref = new \ReflectionClass(\FOG\Pages\HardwareModelManagement::class);
$page = $ref->newInstanceWithoutConstructor();
$obj = $ref->getProperty('obj');
if (PHP_VERSION_ID < 80100) {
    $obj->setAccessible(true);
}
$obj->setValue($page, (new \FOG\Items\HardwareModel())->set('id', 7)->set('name', 'T580'));
$out = [];
foreach ([
    'all' => ['*'],
    'edit' => ['hardwaremodel.view', 'hardwaremodel.edit', 'host.view'],
    'approve' => ['hardwaremodel.view', 'firmware.approve', 'host.view'],
    'nohosts' => ['hardwaremodel.view', 'hardwaremodel.edit', 'firmware.approve']
] as $name => $perms) {
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    ob_start();
    $page->hardwaremodelGeneral();
    $out[$name] = (string)ob_get_clean();
}
while (ob_get_level()) {
    ob_end_clean();
}
echo json_encode($out);
PHPEOF

grep -q 'hardwaremodel-general-form' "$WORK/pages.json" || {
    echo "FAIL: HardwareModelManagement drew no General tab"
    cat "$WORK/errors"
    exit 1
}

node - "$ROOT" "$WORK/pages.json" <<'NODEEOF'
const fs = require('fs');
const path = require('path');
const [ROOT, PAGES] = process.argv.slice(2);
const JSDIR = path.join(ROOT, 'packages/web/management/js');

const jsdom = require(ROOT + '/tests/lib/find-jsdom.js')(ROOT);
if (!jsdom) {
  console.log((process.env.CI ? 'FAIL' : 'SKIP') + ': jsdom is not installed');
  process.exit(process.env.CI ? 1 : 0);
}
const fogPage = require(ROOT + '/tests/lib/fog-page.js');
const pages = JSON.parse(fs.readFileSync(PAGES, 'utf8'));
const same = fogPage.check;

const TABLE = '#hardwaremodel-minimums-table';
const ADD = '#hardwaremodel-minimum-add', EDIT = '#hardwaremodel-minimum-edit', REMOVE = '#hardwaremodel-minimum-remove';
const MODAL = '#hardwaremodel-minimum-modal', SAVE = '#hardwaremodel-minimum-commit', CLOSE = '#hardwaremodel-minimum-cancel';
const ASK = '#hardwaremodel-minimum-delete-modal', YES = '#hardwaremodel-minimum-delete-confirm', NO = '#hardwaremodel-minimum-delete-cancel';
const DEVICE = '#firmware-minimum-device', GUID = '#firmware-minimum-guid';
const VERSION = '#firmware-minimum-version', FORMAT = '#firmware-minimum-format';
const A = 'aaaaaaaa-1111-2222-aaaa-123456789abc', B = 'bbbbbbbb-1111-2222-aaaa-123456789abc';
const C = 'cccccccc-1111-2222-aaaa-123456789abc', D = 'dddddddd-1111-2222-aaaa-123456789abc';
const OK = {msg: 'Hardware model updated!', title: 'ok'};
const row = function(guid, version, versionFormat, device) {
  return {id: guid, device: device || '', guid: guid, version: version, versionFormat: versionFormat};
};

// The page that open() made last.
let current;
// On a busy machine the time of settle() can pass before a timer that another
// timer started has run, so this also gives such a chain its turns.
const settle = async function() {
  await fogPage.settle(current.win);
  for (let i = 0; i < 20; i++) {
    await new Promise(function(done) { setTimeout(done, 2); });
  }
  await fogPage.settle(current.win);
};

/** The General tab for one user. rows: what the server has, and each GET of the
 *  list answers it. A post waits for page.last().reply(). */
function open(html, rows) {
  const win = new jsdom.JSDOM('<!doctype html><body><div class="tab-content"><div class="tab-pane active" id="hardwaremodel-general">'
    + html + '</div></div></body>', {
    runScripts: 'outside-only',
    pretendToBeVisual: true,
    url: fogPage.base + '?node=hardwaremodel&sub=edit&id=7'
  }).window;
  win.Pace = {track: function(fn) { fn(); }, ignore: function(fn) { fn(); }};
  const run = function(rel) {
    win.eval(fs.readFileSync(path.join(JSDIR, rel), 'utf8'));
  };
  ['jquery.min.js', 'bootstrap5.bundle.min.js', 'moment.min.js', 'datatables.min.js', 'dataTables.dateTime.min.js',
    'fog/fog.conditional.fields.js', 'fog/fog.common.js'].forEach(run);
  const $ = win.$;
  const page = {win: win, $: $, rows: rows, lists: [], sent: [], notes: [], reloads: 0};
  $.fx.off = true;
  // The console of the page: a failed read writes there too.
  win.console.error = function() {};
  $.reloadKeepingToasts = function() { page.reloads++; };
  $.notify = function(title, text, type) { page.notes.push([type, text]); };
  $.ajaxTransport('+*', function(opts) {
    return {
      send: function(headers, complete) {
        const reply = function(status, answer) {
          complete(status, 'x', {text: JSON.stringify(answer)}, 'Content-Type: application/json');
        };
        const query = new URL(opts.url, win.location.href).searchParams;
        if (query.get('sub') === 'getMinimumList') {
          page.lists.push([opts.type, query.get('id')]);
          if (page.listError) {
            // Later, as a real answer: DataTables keeps the request first.
            setTimeout(function() { reply(500, {error: page.listError}); }, 0);
          } else {
            reply(200, {data: page.rows});
          }
          return;
        }
        if (opts.type.toUpperCase() !== 'POST' || query.get('tab') !== 'hardwaremodel-minimums') {
          reply(200, {});
          return;
        }
        page.sent.push({
          url: query.get('node') + ' ' + query.get('sub') + ' ' + query.get('id'),
          data: Object.fromEntries(typeof opts.data === 'string' ? new URLSearchParams(opts.data) : opts.data),
          reply: reply
        });
      },
      abort: function() {}
    };
  });
  run('fog/hardwaremodel/fog.hardwaremodel.edit.js');
  page.last = function() { return page.sent[page.sent.length - 1]; };
  page.table = function() { return $(TABLE).DataTable(); };
  // The text of one column, in the order that the user sees.
  page.cells = function(at) {
    return page.table().rows({order: 'applied'}).nodes().toArray()
      .map(function(tr) { return $(tr).children('td').eq(at).text(); });
  };
  page.ticked = function() { return page.table().rows({selected: true}).ids().toArray().sort(); };
  page.tick = function(guids) {
    page.table().rows().deselect();
    page.table().rows(guids.map(function(guid) { return '#' + guid; })).select();
  };
  // A real click: jQuery's trigger() also runs the handlers of a button that is off.
  page.click = function(sel) { $(sel)[0].click(); };
  page.isOff = function() {
    return Array.from(arguments).map(function(sel) { return $(sel).prop('disabled'); });
  };
  page.shown = function(sel) { return $(sel).hasClass('show'); };
  page.title = function() { return $(MODAL + ' .modal-title').text(); };
  page.fields = function() { return [GUID, VERSION, FORMAT].map(function(sel) { return $(sel).val(); }); };
  page.choose = function(at) { $(DEVICE).prop('selectedIndex', at).trigger('change'); };
  page.errors = function() {
    return page.notes.filter(function(note) { return note[0] === 'error'; }).map(function(note) { return note[1]; });
  };
  page.general = function() { return $('#hardwaremodel-general-form textarea').first(); };
  current = page;
  return page;
}
// Four rows, three of them ticked, and the dialog of Remove selected.
async function askRemove() {
  const p = open(pages.all, [A, B, C, D].map(function(guid) { return row(guid, '1.0', 'pair'); }));
  await settle();
  p.tick([A, B, C]);
  p.click(REMOVE);
  await settle();
  return p;
}

(async function() {
  // ------------------------------------------------------------------ the list
  let p = open(pages.all, [row(D, '1.2.3', 'triplet', 'Dock <b>x</b>')]);
  await settle();
  same('the table asks for its rows once, with a GET for this model', [['GET', '7']], p.lists);
  same('the four values of a row', ['Dock <b>x</b>', D, '1.2.3', 'triplet'],
    [0, 1, 2, 3].map(function(at) { return p.cells(at)[0]; }));
  same('a name with a tag is text', 0, p.$(TABLE + ' tbody b').length);
  const card = p.$(TABLE).closest('.card');
  same('the card has its header, and no field but those of the table itself', ['Firmware minimums', 0],
    [card.find('.card-title').text(), card.find('input, select, textarea').filter(function() {
      return !p.$(this).closest('.dt-container').length;
    }).length]);
  same('it is a DataTable, with the buttons that every table has', [true, 1],
    [p.$.fn.dataTable.isDataTable(TABLE), card.find('.buttons-select-all').length]);
  same('every field of a minimum is in the dialog', 4,
    p.$(MODAL).find([DEVICE, GUID, VERSION, FORMAT].join()).length);

  p = open(pages.all, [
    row(A, '1.10.0', 'triplet'), row(B, '1.9.0', 'triplet'), row(C, 'v2-beta <i>', 'plain'), row(D, '1.09.5', 'triplet')
  ]);
  await settle();
  const head = p.$('#hardwaremodel-minimums thead th').filter(function() { return p.$(this).text().trim() === 'Minimum version'; });
  head[0].click();
  await settle();
  same('1.9.0 is before 1.10.0, and a version with letters sorts too',
    ['1.9.0', '1.09.5', '1.10.0', 'v2-beta <i>'], p.cells(2));
  head[0].click();
  await settle();
  same('and the other way round', ['v2-beta <i>', '1.10.0', '1.09.5', '1.9.0'], p.cells(2));

  p = open(pages.all, []);
  await settle();
  same('no minimum: the table says so', 'No firmware minimum is configured.', p.$(TABLE + ' tbody').text().trim());
  same('Edit selected says to select one row, also in an empty table', 'Select one row', p.$(EDIT).attr('title'));

  // --------------------------------------------------------------- the buttons
  p = open(pages.all, [row(A, '1.0', 'pair'), row(B, '1.0', 'pair')]);
  await settle();
  same('no row ticked: Remove and Edit are off, Add is on', [true, true, false], p.isOff(REMOVE, EDIT, ADD));
  same('and Edit says why', 'Select one row', p.$(EDIT).attr('title'));
  p.tick([A]);
  same('one row: both are on', [false, false], p.isOff(REMOVE, EDIT));
  p.tick([A, B]);
  await settle();
  same('two rows: Edit is off, and says why', [false, true, 'Select one row'],
    p.isOff(REMOVE, EDIT).concat(p.$(EDIT).attr('title')));

  // ----------------------------------------------------------------------- Add
  p = open(pages.all, []);
  p.general().val('not saved');
  await settle();
  p.click(ADD);
  await settle();
  same('Add opens the dialog, empty', [true, 'Add firmware minimum', ['', '', '']], [p.shown(MODAL), p.title(), p.fields()]);
  same('it offers the devices with their newest version, as text',
    ['Dock (newest installed version: 1.2.0)', 'Disk <b>two</b> (newest installed version: 3.4)'],
    p.$(DEVICE + ' option').toArray().slice(1).map(function(option) { return p.$(option).text(); }));
  p.choose(2);
  same('a choice fills in the GUID and the format', [C, '', 'pair'], p.fields());
  p.choose(1);
  same('with no minimum in the table, the first GUID of the device', [A, '', 'triplet'], p.fields());
  p.click(SAVE);
  p.click(SAVE);
  same('one post to the edit of this model',
    [1, 'hardwaremodel edit 7', [A, '', 'triplet'], false],
    [p.sent.length, p.last().url,
      [p.last().data.firmwareMinimumGuid, p.last().data.firmwareMinimumVersion, p.last().data.firmwareMinimumFormat],
      'firmwareMinimumRemove' in p.last().data]);
  p.last().reply(400, {error: 'Enter a firmware version that matches the selected format.'});
  await settle();
  same('a refusal keeps the dialog and its text, and shows the reason',
    [true, [A, '', 'triplet'], ['Enter a firmware version that matches the selected format.'], [false], 1],
    [p.shown(MODAL), p.fields(), p.errors(), p.isOff(SAVE), p.lists.length]);
  p.$(GUID).val(B);
  p.$(VERSION).val('1.2.3');
  p.click(SAVE);
  p.rows = [row(B, '1.2.3', 'triplet', 'Dock')];
  p.last().reply(202, OK);
  await settle();
  same('a save closes the dialog and loads the table again', [false, 2, [B]], [p.shown(MODAL), p.lists.length, p.cells(1)]);
  p.click(ADD);
  await settle();
  same('the next Add is empty', ['', '', ''], p.fields());
  p.choose(1);
  same('the GUID that has a minimum now comes first, with no page load', [B, '', 'triplet'], p.fields());
  p.$(GUID).val('');
  p.click(SAVE);
  await settle();
  same('an empty GUID is refused in the dialog', [2, 1], [p.sent.length, p.$(MODAL + ' .is-invalid').length]);
  p.click(CLOSE);
  await settle();
  p.click(ADD);
  await settle();
  same('and the next Add has no mark of it', [true, 0, 0],
    [p.shown(MODAL), p.$(MODAL + ' .is-invalid').length, p.$(MODAL + ' .invalid-feedback').length]);
  p.click(CLOSE);
  await settle();

  // ---------------------------------------------------------------------- Edit
  p.tick([B]);
  p.click(EDIT);
  await settle();
  same('Edit opens the dialog with the row', [true, 'Edit firmware minimum', [B, '1.2.3', 'triplet']],
    [p.shown(MODAL), p.title(), p.fields()]);
  same('the GUID cannot be changed, and there is no device to choose', [true, 1],
    [p.$(GUID).prop('readonly'), p.$(DEVICE).closest('.d-none').length]);
  p.$(VERSION).val('1.10.0');
  p.click(SAVE);
  same('it posts the GUID of the row', [B, '1.10.0', 'triplet'],
    [p.last().data.firmwareMinimumGuid, p.last().data.firmwareMinimumVersion, p.last().data.firmwareMinimumFormat]);
  p.rows = [row(B, '1.10.0', 'triplet', 'Dock')];
  p.last().reply(202, OK);
  await settle();
  same('the row shows the new version, and there is one row', [false, ['1.10.0']], [p.shown(MODAL), p.cells(2)]);
  p.click(ADD);
  await settle();
  same('Add after Edit: its own title, empty fields, a GUID to type and the devices',
    ['Add firmware minimum', ['', '', ''], false, 0, ''],
    [p.title(), p.fields(), p.$(GUID).prop('readonly'), p.$(DEVICE).closest('.d-none').length, p.$(DEVICE).val()]);
  same('the page did not load again, and the text in the General form stays', [0, 'not saved'], [p.reloads, p.general().val()]);

  // -------------------------------------------------------------------- Remove
  p = await askRemove();
  p.general().val('not saved');
  same('Remove selected asks first, in a dialog of its own', [true, 'Delete 3 selected', 0],
    [p.shown(ASK), p.$(YES).text(), p.sent.length]);
  p.click(NO);
  await settle();
  same('Cancel removes nothing', [false, 0, [false]], [p.shown(ASK), p.sent.length, p.isOff(REMOVE)]);
  p.click(REMOVE);
  await settle();
  p.tick([D]);
  p.click(YES);
  p.click(YES);
  same('one post at a time, for the rows of when the dialog opened',
    [1, 'hardwaremodel edit 7', {firmwareMinimumGuid: A, firmwareMinimumRemove: '1'}],
    [p.sent.length, p.last().url, p.last().data]);
  p.tick([A, B, C]);
  same('Remove selected is off during the run, also when the ticks change', [true], p.isOff(REMOVE));
  p.last().reply(202, OK);
  same('then the second', [2, B], [p.sent.length, p.last().data.firmwareMinimumGuid]);
  p.last().reply(403, {error: 'Not this one.'});
  same('a refusal does not stop the third', [3, C], [p.sent.length, p.last().data.firmwareMinimumGuid]);
  same('the table loads at the end, not before', 1, p.lists.length);
  p.rows = [row(B, '1.0', 'pair'), row(D, '1.0', 'pair')];
  p.last().reply(202, OK);
  await settle();
  same('the refused row stays with its tick, and the dialog is closed', [[B, D], [B], false, 2, 3],
    [p.cells(1), p.ticked(), p.shown(ASK), p.lists.length, p.sent.length]);
  same('the reason of the refusal shows, and no other error', ['Not this one.'], p.errors());
  same('Remove selected works again', [false], p.isOff(REMOVE));
  same('and the page did not load again', [0, 'not saved'], [p.reloads, p.general().val()]);

  // A request with no answer.
  p = await askRemove();
  p.click(YES);
  p.last().reply(202, OK);
  p.rows = p.rows.slice(1);
  p.last().reply(0, null);
  await settle();
  same('after a request with no answer no more posts go out, and the table loads again', [2, false, 2, [false]],
    [p.sent.length, p.shown(ASK), p.lists.length, p.isOff(REMOVE)]);
  same('and the page says so once', 1,
    p.errors().filter(function(text) { return text === 'The server gave no answer.'; }).length);

  // Esc and Cancel during a run.
  const ends = {
    Esc: function() {
      p.win.document.activeElement.dispatchEvent(new p.win.KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));
    },
    Cancel: function() { p.click(NO); }
  };
  for (const how of Object.keys(ends)) {
    p = await askRemove();
    p.click(YES);
    // A browser takes the focus off a button that is turned off, and an Esc
    // with no focus in the dialog does not reach it.
    same('Cancel has the focus during the run', [false, NO], [p.$(NO).prop('disabled'), '#' + p.win.document.activeElement.id]);
    ends[how]();
    await settle();
    same(how + ' during a run closes the dialog, and Remove selected waits for the open request',
      [false, 1, 1, [true]], [p.shown(ASK), p.sent.length, p.lists.length, p.isOff(REMOVE)]);
    p.rows = p.rows.slice(1);
    p.last().reply(202, OK);
    await settle();
    same('after ' + how + ' no more posts go out, and the table loads again', [1, 2, [B, C, D], [B, C], [false]],
      [p.sent.length, p.lists.length, p.cells(1), p.ticked(), p.isOff(REMOVE)]);
    same('after ' + how + ' there is no error', [], p.errors());
    p.click(REMOVE);
    await settle();
    p.click(YES);
    same('and the next run posts again', [2, B], [p.sent.length, p.last().data.firmwareMinimumGuid]);
  }

  // --------------------------------------------------------------- permissions
  for (const who of ['edit', 'approve']) {
    p = open(pages[who], [row(A, '1.0', 'pair', 'Dock')]);
    await settle();
    p.$(TABLE + ' tbody td').first().trigger('click');
    same(who + ' alone: the rows, and no tick, button or dialog', [[A], [], 0, 0, 0],
      [p.cells(1), p.ticked(), p.$('#hardwaremodel-minimums .btn-actionbox').length,
        p.$('#hardwaremodel-minimums .buttons-select-all').length, p.$('[id^="hardwaremodel-minimum-"]').length]);
  }
  p = open(pages.nohosts, []);
  await settle();
  p.click(ADD);
  await settle();
  same('without host.view the dialog has no device to choose', [true, 0], [p.shown(MODAL), p.$(DEVICE).length]);

  // ------------------------------------------------- a failed read, and no table
  p = open(pages.all, [row(A, '1.0', 'pair')]);
  await settle();
  p.listError = 'No read.';
  p.table().ajax.reload();
  await settle();
  same('a failed read shows the reason of the server', ['HTTP 500 - No read.'], p.errors());
  p = open('', []);
  await settle();
  same('with no table on the page the script asks for nothing', [[], []], [p.lists, p.notes]);

  fogPage.finish();
}()).catch(function(e) {
  console.log('FAIL: ' + (e && e.stack || e));
  process.exit(1);
});
NODEEOF
