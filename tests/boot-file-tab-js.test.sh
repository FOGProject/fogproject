#!/bin/bash
#
# The Local files tab of Kernel Update and Initrd Update in the browser (#4206).
#
# This EXECUTES the real fog.common.js and the script of each page, with jQuery,
# DataTables and Bootstrap on a DOM (jsdom), on the HTML that KernelManagement
# draws. Only the server is a stand-in. It checks that:
#  - the list is a table that can be searched and sorted, and no row has a
#    button; Size and Modified sort by number, and Role by its order;
#  - a file name, a version or a reason with a tag is text, also in a search;
#  - a file that two settings use shows two badges;
#  - each button is on only for the rows that it applies to, and says why not;
#  - each dialog names its files, and its Cancel posts nothing;
#  - each post goes to node=kernels with the fields of its handler;
#  - several files go one at a time: a refusal does not stop the next one, and
#    no answer, Cancel and Esc stop the rest;
#  - the table loads again after an action, the page does not, and the tab stays;
#  - a user with settings.view alone gets no ticks and no buttons;
#  - a page that opens by AJAX does not post twice;
#  - the table of releases on the other tab is the same as before.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node, php or jsdom missing the test FAILS if CI is
# set, and prints SKIP otherwise.
#
# Usage: bash tests/boot-file-tab-js.test.sh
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
mkdir "$WORK/boot"
echo x >"$WORK/boot/old.bin"

FOG_TEST_ROOT="$ROOT" FOG_TEST_BOOT="$WORK/boot" php >"$WORK/pages.json" 2>"$WORK/errors" <<'PHPEOF'
<?php
require_once getenv('FOG_TEST_ROOT') . '/tests/lib/fog-test-harness.php';
FogTestHarness::boot('boot-file-tab-js');
defined('FOG_VERSION') || define('FOG_VERSION', '1.9.0');
FogTestHarness::fakeDb();
class BootFileTabJsPage extends \FOG\Pages\KernelManagement
{
    protected static function jsonSend($code, $body)
    {
        throw new \Error((string)$body);
    }
}
$user = (new \FOG\Items\User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
/** One page for a user. */
$draw = static function (string $type, array $perms, string $dir): string {
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    FogTestHarness::setStatic('FOGBase', '_settingsCache', [
        'FOG_TFTP_PXE_KERNEL_DIR' => ['value' => $dir, 'ts' => time()]
    ]);
    $GLOBALS['node'] = 'kernels';
    $GLOBALS['sub'] = $type;
    ob_start();
    (new \ReflectionClass(BootFileTabJsPage::class))->newInstanceWithoutConstructor()->{$type}();
    return (string)ob_get_clean();
};
$dir = (string)getenv('FOG_TEST_BOOT');
$edit = ['settings.view', 'settings.edit'];
$out = [
    'gone' => $draw('kernel', $edit, $dir . '/none'),
    'view' => $draw('kernel', ['settings.view'], $dir),
    'kernel' => $draw('kernel', $edit, $dir),
    'initrd' => $draw('initrd', $edit, $dir)
];
try {
    (new \ReflectionClass(BootFileTabJsPage::class))->newInstanceWithoutConstructor()->getBootFileList();
} catch (\Error $answer) {
    $out['answer'] = json_decode($answer->getMessage(), true);
}
while (ob_get_level()) {
    ob_end_clean();
}
echo json_encode($out);
FogTestHarness::verdict(0);
PHPEOF

grep -q '"answer":{"data":' "$WORK/pages.json" || {
    echo "FAIL: KernelManagement served no list of the local files"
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
const pages = JSON.parse(fs.readFileSync(PAGES, 'utf8'));

let failures = 0;
function check(name, cond, got) {
  if (cond) {
    console.log('ok  ' + name);
  } else {
    console.log('FAIL: ' + name + (got === undefined ? '' : ' (got ' + JSON.stringify(got) + ')'));
    failures++;
  }
}
function same(name, want, got) {
  check(name, JSON.stringify(want) === JSON.stringify(got), got);
}
const settle = function(ms) {
  return new Promise(function(done) { setTimeout(done, ms || 40); });
};
const NO_ANSWER = 'The server gave no answer.';
const TABLE = '#bootfile-table';
const BUTTONS = ['delete', 'keep', 'unkeep', 'default'];

const KERNEL = [
  {key: 'FOG_TFTP_PXE_KERNEL', label: 'Default kernel, x86_64'},
  {key: 'FOG_TFTP_PXE_KERNEL_32', label: 'Default kernel, i386'},
  {key: 'FOG_TFTP_PXE_KERNEL_ARM', label: 'Default kernel, ARM64'}
];
const PAYLOAD = [{key: 'FOG_MEMTEST_KERNEL', label: 'Memtest payload'}];
/** A row as getBootFileList sends it. */
const file = function(name, more) {
  return Object.assign({
    name: name, same: [], role: 'kernel', roleLabel: 'FOS Kernel', roleOrder: 0, version: '6.18.65', release: '',
    releaseReason: 'not recorded on this file', size: 1024, sizeText: '1.00 KiB', mtime: 1700000000,
    modified: '2023-11-14 10:13 PM UTC', inUse: [], pinned: false, settings: KERNEL, canDelete: true
  }, more);
};
const other = {role: 'unclassified', roleLabel: 'Unclassified', roleOrder: 3, version: '', settings: []};
// As text, "1.00 GiB" is before "50.00 KiB", and 01/02/2027 before 12/05/2026.
const LIST = [
  file('bzImage', {same: ['bzImage.20261227'], release: '20261227', inUse: ['FOG_TFTP_PXE_KERNEL', 'FOG_TFTP_PXE_KERNEL_32'],
    canDelete: false, size: 9437184, sizeText: '9.00 MiB', mtime: 1796457600, modified: '12/05/2026 8:00 am UTC'}),
  file('bzImage.20261227', {same: ['bzImage'], size: 51200, sizeText: '50.00 KiB', mtime: 1798876800, modified: '01/02/2027 8:00 am UTC'}),
  file('bzImage.kept', {pinned: true, canDelete: false, size: 1073741824, sizeText: '1.00 GiB', mtime: 1796025600, modified: '11/30/2026 8:00 am UTC'}),
  file('init.xz', {role: 'init', roleLabel: 'FOS Init', roleOrder: 1, settings: [
    {key: 'FOG_PXE_BOOT_IMAGE', label: 'Default init, x86_64'}, {key: 'FOG_PXE_BOOT_IMAGE_32', label: 'Default init, i386'}
  ]}),
  file('memtest.bin', {role: 'payload', roleLabel: 'Boot Payload', roleOrder: 2, settings: PAYLOAD, version: ''}),
  file('refind.conf', Object.assign({canDelete: false}, other)),
  file('a & <b>old</b> $&.bin', Object.assign({}, other, {version: '<i>1</i>', releaseReason: '<u>why</u>', same: ['<s>x</s>']}))
];
const TAGGED = 'a & <b>old</b> $&.bin';

/** A page for one user, with every request that it sends. opts: type (kernel or
 *  initrd), list, fail (the status of the list), fade (the dialogs take a moment
 *  to open and to close, as in a browser) and twice (the page opens again by
 *  AJAX). */
async function open(html, opts) {
  opts = opts || {};
  const type = opts.type || 'kernel';
  const dom = new jsdom.JSDOM('<!doctype html><body>'
    + (opts.fade ? '<style>.modal, .modal-dialog, .modal-backdrop { transition-duration: 0.1s; }</style>' : '')
    + '<input type="hidden" id="pageLength" value="25"><div id="ajaxPageWrapper">' + html + '</div></body>', {
    runScripts: 'outside-only',
    pretendToBeVisual: true,
    virtualConsole: new jsdom.VirtualConsole(),
    url: 'https://fog.example/fog/management/index.php?node=kernels&sub=' + type
  });
  const win = dom.window;
  const page = {win: win, list: opts.list || LIST, fail: opts.fail, loads: [], sent: [], toasts: [], reloads: 0, errors: []};
  win.addEventListener('error', function(e) { page.errors.push(e.message); });
  win.Pace = {track: function(fn) { fn(); }, ignore: function(fn) { fn(); }};
  const run = function(rel) {
    win.eval(fs.readFileSync(path.join(JSDIR, rel), 'utf8'));
  };
  ['jquery.min.js', 'bootstrap5.bundle.min.js', 'moment.min.js', 'datatables.min.js', 'dataTables.dateTime.min.js'].forEach(run);
  const $ = page.$ = win.$;
  $.fx.off = true;
  win.confirm = function() { page.errors.push('window.confirm()'); return true; };
  // fog.common.js draws the tab as it loads, so the server is there first.
  $.ajaxTransport('+*', function(request) {
    return {
      send: function(headers, complete) {
        const url = new win.URL(request.url, win.location.href);
        const data = Object.fromEntries(new URLSearchParams(request.data || ''));
        const reply = function(status, answer) {
          complete(status, 'x', {text: JSON.stringify(answer)}, 'Content-Type: application/json');
        };
        const sub = url.searchParams.get('sub') || '';
        if (sub === 'getBootFileList') {
          page.loads.push([url.searchParams.get('node'), request.type.toUpperCase()]);
          setTimeout(function() {
            if (page.fail) {
              reply(page.fail, {error: 'The boot directory cannot be read.'});
            } else {
              reply(200, {data: JSON.parse(JSON.stringify(page.list))});
            }
          }, 1);
          return;
        }
        if (!/^bootfile/.test(sub)) {
          reply(200, {});
          return;
        }
        page.sent.push({
          node: url.searchParams.get('node'), sub: sub, type: request.type.toUpperCase(), data: data, reply: reply,
          drop: function() { complete(0, 'error', {}, ''); }
        });
      },
      abort: function() {}
    };
  });
  run('fog/fog.conditional.fields.js');
  run('fog/fog.common.js');
  $.reloadKeepingToasts = function() { page.reloads++; };
  $.notifyFromAPI = function(answer, jqXHR) { page.toasts.push([jqXHR.status, answer && (answer.msg || answer.error)]); };
  $.notify = function(title, text, type) { page.toasts.push([title, text, type]); };
  run('fog/kernels/fog.kernels.' + type + '.js');
  if (opts.twice) {
    // As doPageLoad() does: new elements, and the shared setup again.
    $('#ajaxPageWrapper').empty().html(html);
    win.eval('reinitialize();');
    run('fog/kernels/fog.kernels.' + type + '.js');
  }
  page.api = function() { return $(TABLE).DataTable(); };
  page.trs = function() { return $(TABLE + ' tbody tr').toArray(); };
  // The row of a file. The ID of a row is a file name, which no selector takes as it is.
  page.tr = function(name) { return $(win.document.getElementById(name)); };
  page.names = function() { return page.trs().map(function(tr) { return tr.id; }); };
  page.cell = function(name, at) { return page.tr(name).children().eq(at); };
  page.click = function(sel) { $(sel)[0].click(); };
  page.head = async function(title) {
    $('#bootfiles .dt-scroll-head thead th').filter(function() { return $(this).text().trim() === title; })[0].click();
    await settle(10);
  };
  page.search = function(text) { page.api().search(text).draw(); return page.names(); };
  page.press = async function(name) { page.click('#bootfile-' + name); await settle(); };
  page.tick = async function() {
    Array.from(arguments).forEach(function(name) { page.tr(name).children().first().trigger('click'); });
    await settle(10);
  };
  page.ticked = function() {
    return page.api().rows({selected: true}).data().toArray().map(function(row) { return row.name; });
  };
  page.on = function() { return BUTTONS.filter(function(name) { return !$('#bootfile-' + name).prop('disabled'); }); };
  page.hint = function(name) { return $('#bootfile-' + name).attr('title'); };
  page.shows = function(name) { return $('#bootfile-' + name + '-modal').hasClass('show'); };
  page.isOff = function(name) { return $('#bootfile-' + name).prop('disabled'); };
  page.listed = function() {
    return $('#bootfile-delete-list li').toArray().map(function(li) { return $(li).text(); });
  };
  page.last = function() { return page.sent[page.sent.length - 1]; };
  page.posts = function() { return page.sent.map(function(one) { return [one.sub, one.data]; }); };
  page.noAnswers = function() { return page.toasts.filter(function(toast) { return toast[1] === NO_ANSWER; }).length; };
  page.tab = function() { return $('#' + type + '-local').hasClass('active'); };
  await settle();
  if ($('a[href="#' + type + '-local"]').length) {
    $('a[href="#' + type + '-local"]').tab('show');
    await settle();
  }
  return page;
}

(async function() {
  // ------------------------------------------------------- the list and its cells
  same('the rows of this test have the fields of the server', Object.keys(pages.answer.data[0]), Object.keys(file('x')));
  let p;
  for (const type of ['kernel', 'initrd']) {
    p = await open(pages[type], {type: type});
    same(type + ': the list is a DataTable, loaded once from node=kernels, in the order of the server',
      [true, [['kernels', 'GET']], LIST.map(function(row) { return row.name; })],
      [p.$.fn.dataTable.isDataTable(TABLE), p.loads, p.names()]);
    same(type + ': the columns, and no Actions', ['File', 'Role', 'Version', 'FOS Release', 'Size', 'Modified', 'In use as', 'Keep'],
      p.$(TABLE + ' thead th').toArray().map(function(th) { return p.$(th).text().trim(); }));
    same(type + ': no row has a button, a link or a field', 0, p.$(TABLE + ' tbody').find('button, a, input, select').length);
    same(type + ': it has a search, and the toolbar has Refresh and Select All', [1, 1, 1],
      [p.$('#bootfiles .dt-search input').length,
        p.$('#bootfiles .fog-dt-toolbar button').filter(function() { return p.$(this).text().trim() === 'Refresh'; }).length,
        p.$('#bootfiles .buttons-select-all').length]);
    same(type + ': the table of releases keeps its columns, and no error', [5, true, []],
      [p.$('#dataTable').DataTable().columns().count(), p.$('#dataTable').DataTable().settings()[0].aoColumns[0].data === 'tag_name', p.errors]);
    same(type + ': the row of buttons is right after the table', 1, p.$(TABLE).closest('.dt-container').nextAll('.btn-actionbox').length);
  }
  p = await open(pages.kernel);
  same('the same contents are on a line of their own', ['bzImage', 1, 'same contents as bzImage.20261227'],
    [p.cell('bzImage', 0).find('code').text(), p.cell('bzImage', 0).find('br').length, p.cell('bzImage', 0).find('small').text()]);
  same('and the other file names this one', 'same contents as bzImage', p.cell('bzImage.20261227', 0).find('small').text());
  same('a file with other contents has one line', 'init.xz', p.cell('init.xz', 0).text());
  same('a file that two settings use has two badges', ['FOG_TFTP_PXE_KERNEL', 'FOG_TFTP_PXE_KERNEL_32'],
    p.cell('bzImage', 6).find('.badge').toArray().map(function(badge) { return p.$(badge).text(); }));
  same('and no HTML text', 'FOG_TFTP_PXE_KERNEL FOG_TFTP_PXE_KERNEL_32', p.cell('bzImage', 6).text());
  same('a file that no setting uses has a dash', ['—', 0], [p.cell('init.xz', 6).text(), p.cell('init.xz', 6).find('.badge').length]);
  same('the badge Kept, or a dash', ['Kept', 1, '—'],
    [p.cell('bzImage.kept', 7).text(), p.cell('bzImage.kept', 7).find('.badge').length, p.cell('bzImage', 7).text()]);
  same('the version, and "not readable"', ['6.18.65', 'not readable'], [p.cell('bzImage', 2).text(), p.cell('refind.conf', 2).text()]);
  same('the release, and the reason when there is none', ['20261227', 'not recorded on this file'],
    [p.cell('bzImage', 3).text(), p.cell('init.xz', 3).text()]);
  same('tags are text', [TAGGED, 'same contents as <s>x</s>', '<i>1</i>', '<u>why</u>', 0],
    [p.cell(TAGGED, 0).find('code').text(), p.cell(TAGGED, 0).find('small').text(), p.cell(TAGGED, 2).text(),
      p.cell(TAGGED, 3).text(), p.$(TABLE + ' tbody').find('b, i, u, s').length]);

  // --------------------------------------------------------- the search and the sort
  same('a search finds a name', ['init.xz'], p.search('init.xz'));
  same('a role', ['memtest.bin'], p.search('Boot Payload'));
  same('a setting', ['bzImage'], p.search('PXE_KERNEL_32'));
  same('and a name with a tag, as text', [TAGGED], p.search('& <b>old'));
  p.search('');
  const three = function() {
    return p.names().filter(function(name) { return /^bzImage/.test(name); });
  };
  await p.head('Size');
  same('50 KiB, 9 MiB and 1 GiB sort by bytes', ['bzImage.20261227', 'bzImage', 'bzImage.kept'], three());
  await p.head('Size');
  same('and down', ['bzImage.kept', 'bzImage', 'bzImage.20261227'], three());
  await p.head('Modified');
  same('Modified sorts by time', ['bzImage.kept', 'bzImage', 'bzImage.20261227'], three());
  await p.head('Role');
  same('Role sorts by its order', ['init.xz', 'memtest.bin'], p.names().slice(3, 5));
  await p.head('Role');
  same('and down', ['memtest.bin', 'init.xz'], p.names().slice(2, 4));

  // ------------------------------------------------- the buttons and the ticked rows
  p = await open(pages.kernel);
  same('nothing ticked: every button is off', [], p.on());
  same('and says what to select', ['Select one or more rows first', 'Select one or more files that are not kept',
    'Select one or more kept files', 'Select one row'], BUTTONS.map(p.hint));
  await p.tick('bzImage', 'bzImage.20261227');
  same('the example of the issue: with bzImage ticked too, Delete is off', ['keep'], p.on());
  same('and says why', 'A setting uses bzImage. Point that setting at another file first.', p.hint('delete'));
  await p.tick('bzImage');
  same('with the other one alone it is on', [['bzImage.20261227'], ['delete', 'keep', 'default']], [p.ticked(), p.on()]);
  same('and has no hint', undefined, p.hint('delete'));
  await p.tick('bzImage.20261227', 'bzImage.kept');
  same('a kept file', [['unkeep', 'default'], 'bzImage.kept is kept. Stop keeping it first.'], [p.on(), p.hint('delete')]);
  await p.tick('init.xz');
  same('with a file that is not kept: Keep and Stop keeping', ['keep', 'unkeep'], p.on());
  same('Set as default says to select one', 'Select one row', p.hint('default'));
  await p.tick('init.xz', 'bzImage.kept', 'refind.conf');
  same('a file of the boot menu', [['keep'], 'FOG needs refind.conf for the boot menu.', 'No setting can use an unclassified file.'],
    [p.on(), p.hint('delete'), p.hint('default')]);
  await p.tick('bzImage.kept');
  same('the reason is that of the first such file', 'bzImage.kept is kept. Stop keeping it first.', p.hint('delete'));
  await p.tick('refind.conf', 'bzImage.kept', TAGGED);
  same('another unclassified file can be deleted', ['delete', 'keep'], p.on());

  // -------------------------------------------------------------------- Delete
  await p.press('delete');
  same('the dialog names the file, as text', [true, [TAGGED], 'Delete'], [p.shows('delete'), p.listed(), p.$('#bootfile-delete-confirm').text()]);
  await p.press('delete-cancel');
  same('Cancel posts nothing', [false, 0, [TAGGED]], [p.shows('delete'), p.sent.length, p.ticked()]);

  const threeNames = ['bzImage.20261227', 'init.xz', 'memtest.bin'];
  p = await open(pages.kernel);
  await p.tick(...threeNames);
  await p.press('delete');
  same('three files', threeNames, p.listed());
  p.click('#bootfile-delete-confirm');
  p.click('#bootfile-delete-confirm');
  same('one request at a time, with the name only', [['bootfiledelete', {name: 'bzImage.20261227'}]], p.posts());
  same('to node=kernels', ['kernels', 'POST'], [p.last().node, p.last().type]);
  same('every button is off meanwhile', [[], true], [p.on(), p.isOff('delete-confirm')]);
  p.last().reply(200, {msg: 'bzImage.20261227 deleted.'});
  p.last().reply(400, {error: 'init.xz is in use.'});
  same('a refusal does not stop the next one', threeNames, p.posts().map(function(post) { return post[1].name; }));
  p.list = LIST.filter(function(row) { return row.name !== 'bzImage.20261227' && row.name !== 'memtest.bin'; });
  p.last().reply(200, {msg: 'memtest.bin deleted.'});
  await settle();
  same('each answer shows, the reason of the second too',
    [[200, 'bzImage.20261227 deleted.'], [400, 'init.xz is in use.'], [200, 'memtest.bin deleted.']], p.toasts);
  same('the dialog closes, the table loads again, the page does not, and the tab stays', [false, 2, 0, true, 5],
    [p.shows('delete'), p.loads.length, p.reloads, p.tab(), p.trs().length]);
  same('the refused file keeps its tick', [['init.xz'], ['delete', 'keep', 'default']], [p.ticked(), p.on()]);
  await p.press('delete');
  same('the dialog works again', [true, ['init.xz'], false], [p.shows('delete'), p.listed(), p.isOff('delete-confirm')]);

  // No answer: status 0.
  p = await open(pages.kernel);
  await p.tick(...threeNames);
  await p.press('delete');
  p.click('#bootfile-delete-confirm');
  p.last().reply(200, {msg: 'ok'});
  p.last().drop();
  await settle();
  same('after no answer no third post goes out', ['bzImage.20261227', 'init.xz'], p.posts().map(function(post) { return post[1].name; }));
  same('the page says so once', 1, p.noAnswers());
  same('the table loads again, and the files that stay keep their tick', [2, ['init.xz', 'memtest.bin']], [p.loads.length, p.ticked()]);

  // An error page of the server in place of JSON is an answer.
  p = await open(pages.kernel);
  await p.tick('init.xz', 'memtest.bin');
  await p.press('delete');
  p.click('#bootfile-delete-confirm');
  p.last().reply(502, null);
  p.last().reply(200, {msg: 'ok'});
  await settle();
  same('a 502 does not stop the next file, and is not "no answer"', [2, 0], [p.sent.length, p.noAnswers()]);

  for (const how of ['Esc', 'Cancel']) {
    p = await open(pages.kernel);
    await p.tick(...threeNames);
    await p.press('delete');
    p.click('#bootfile-delete-confirm');
    // A browser sends no key to a button that is off, so the focus must move.
    same('during a run the focus is on Cancel, which works', ['bootfile-delete-cancel', false],
      [p.win.document.activeElement.id, p.win.document.activeElement.disabled]);
    if (how === 'Esc') {
      p.win.document.activeElement.dispatchEvent(new p.win.KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));
    } else {
      p.click('#bootfile-delete-cancel');
    }
    await settle();
    same(how + ' closes the dialog, and the buttons wait for the open request', [false, [], 1], [p.shows('delete'), p.on(), p.loads.length]);
    p.last().reply(200, {msg: 'ok'});
    await settle();
    same('no more posts go out after ' + how + ', and the table loads again', [1, 2, 0], [p.sent.length, p.loads.length, p.noAnswers()]);
    same('the files that were not sent keep their tick', ['init.xz', 'memtest.bin'], p.ticked());
  }

  // ------------------------------------------------------ Keep and Stop keeping
  p = await open(pages.kernel);
  await p.tick('init.xz', 'bzImage.kept');
  p.click('#bootfile-keep');
  same('Keep selected posts only the file that is not kept', [['bootfilekeep', {name: 'init.xz', keep: '1'}]], p.posts());
  same('and the buttons are off while it runs', [], p.on());
  p.list = LIST.map(function(row) { return row.name === 'init.xz' ? Object.assign({}, row, {pinned: true, canDelete: false}) : row; });
  p.last().reply(200, {msg: 'init.xz will be kept.'});
  await settle();
  same('one post, no dialog, and the table shows the badge', [1, 0, 'Kept', 2, 0, true],
    [p.sent.length, p.$('.modal.show').length, p.cell('init.xz', 7).text(), p.loads.length, p.reloads, p.tab()]);
  p = await open(pages.kernel);
  await p.tick('init.xz', 'bzImage.kept');
  p.click('#bootfile-unkeep');
  p.last().reply(200, {msg: 'ok'});
  await settle();
  same('Stop keeping selected posts only the kept file', [['bootfilekeep', {name: 'bzImage.kept', keep: '0'}]], p.posts());
  same('and the ticks go', [], p.ticked());

  // ------------------------------------------------------------- Set as default
  const options = function() {
    return p.$('#bootfile-default-key option').toArray().map(function(option) { return option.value; });
  };
  p = await open(pages.kernel);
  await p.tick('bzImage.20261227');
  await p.press('default');
  same('the dialog names the file', [true, 'Choose the setting that points at bzImage.20261227.'],
    [p.shows('default'), p.$('#bootfile-default-question').text()]);
  same('and has the settings for its role', [''].concat(KERNEL.map(function(setting) { return setting.key; })), options());
  same('nothing is chosen, so its button is off', ['', true], [p.$('#bootfile-default-key').val(), p.isOff('default-confirm')]);
  await p.press('default-cancel');
  same('Cancel posts nothing', [false, 0], [p.shows('default'), p.sent.length]);
  await p.press('default');
  p.$('#bootfile-default-key').val('FOG_TFTP_PXE_KERNEL_ARM').trigger('change');
  p.click('#bootfile-default-confirm');
  p.click('#bootfile-default-confirm');
  same('it posts once, the name and the key', [['bootfiledefault', {name: 'bzImage.20261227', key: 'FOG_TFTP_PXE_KERNEL_ARM'}]], p.posts());
  p.last().reply(400, {error: 'no'});
  await settle();
  same('a refusal keeps the dialog and the choice', [true, 'FOG_TFTP_PXE_KERNEL_ARM', false],
    [p.shows('default'), p.$('#bootfile-default-key').val(), p.isOff('default-confirm')]);
  p.click('#bootfile-default-confirm');
  p.last().reply(200, {msg: 'ok'});
  await settle();
  same('then the dialog closes, the table loads again, and the page does not', [2, false, 3, 0, true],
    [p.sent.length, p.shows('default'), p.loads.length, p.reloads, p.tab()]);
  await p.tick('memtest.bin');
  await p.press('default');
  same('one setting is chosen', [['FOG_MEMTEST_KERNEL'], 'FOG_MEMTEST_KERNEL', false],
    [options(), p.$('#bootfile-default-key').val(), p.isOff('default-confirm')]);
  same('no error on the page, and no window.confirm()', [], p.errors);

  // --------------------------------------- clicks while a dialog opens or closes
  p = await open(pages.kernel, {fade: true});
  await p.tick(...threeNames);
  p.click('#bootfile-delete');
  p.click('#bootfile-delete-confirm');
  same('a click on Delete while the dialog still opens starts the run', 1, p.sent.length);
  await settle(300);
  same('Delete stays off when the dialog is open, and Cancel is on', [true, true, false],
    [p.shows('delete'), p.isOff('delete-confirm'), p.isOff('delete-cancel')]);
  p.$('#bootfile-delete-confirm').trigger('click');
  same('and a second run does not start', 1, p.sent.length);
  p.click('#bootfile-delete-cancel');
  p.last().reply(200, {msg: 'ok'});
  await settle(300);
  same('so Cancel stops all of it', [1, false], [p.sent.length, p.shows('delete')]);
  for (const how of ['Cancel', 'Esc', 'A click beside the dialog', 'Another key', 'A drag out of the dialog']) {
    p = await open(pages.kernel, {fade: true});
    await p.tick(...threeNames);
    p.click('#bootfile-delete');
    // The backdrop comes first. A user sees the dialog after that, still fading.
    for (let i = 0; i < 500 && p.$('#bootfile-delete-modal').css('display') === 'none'; i++) {
      await settle(1);
    }
    p.click('#bootfile-delete-confirm');
    if (how === 'Cancel') {
      p.click('#bootfile-delete-cancel');
    } else if (/^A (click|drag)/.test(how)) {
      // A browser sends the click of a drag to the element around both ends.
      p.$(/click/.test(how) ? '#bootfile-delete-modal' : '#bootfile-delete-list li')[0]
        .dispatchEvent(new p.win.MouseEvent('mousedown', {bubbles: true}));
      p.click('#bootfile-delete-modal');
    } else {
      p.win.document.activeElement.dispatchEvent(new p.win.KeyboardEvent('keydown',
        {key: how === 'Esc' ? 'Escape' : 'Shift', bubbles: true}));
    }
    await settle(300);
    p.last().reply(200, {msg: 'ok'});
    if (/key|drag/.test(how)) {
      same(how + ' while the dialog still opens does not stop the run', 2, p.sent.length);
      continue;
    }
    await settle(300);
    same(how + ' while the dialog still opens stops the run, and the dialog closes', [1, false, ['init.xz', 'memtest.bin']],
      [p.sent.length, p.shows('delete'), p.ticked()]);
  }

  // ------------------------------------------------- loads that fail or come late
  p = await open(pages.kernel);
  await p.tick('init.xz');
  p.api().ajax.reload(null, false);
  p.click('#bootfile-keep');
  p.last().reply(200, {msg: 'ok'});
  await settle();
  same('a load that was open when the run ended does not tick the file again', [[], 7], [p.ticked(), p.trs().length]);
  // A search draws the table while a load is open.
  p = await open(pages.kernel);
  await p.tick('init.xz');
  p.click('#bootfile-keep');
  p.last().reply(400, {error: 'no'});
  p.click('#bootfile-keep');
  p.last().reply(200, {msg: 'ok'});
  p.search('init');
  await settle();
  same('a search during the load after a second try does not tick the file again', [], p.ticked());
  p.search('');
  await p.tick('init.xz');
  p.api().ajax.reload(null, false);
  p.tr('init.xz').children().first().trigger('click');
  p.search('init');
  await settle();
  same('nor a file that the user cleared during the load', [], p.ticked());
  p.search('');
  p.list = LIST.concat([file('odd (1.bin')]);
  p.api().ajax.reload();
  await settle();
  await p.tick('odd (1.bin', 'init.xz');
  same('a name that is no selector can be ticked', ['init.xz', 'odd (1.bin'], p.ticked().sort());
  p.list = LIST;
  p.api().ajax.reload();
  await settle();
  same('and a ticked file that is gone breaks nothing', [['init.xz'], 7, []], [p.ticked(), p.trs().length, p.errors]);
  p.fail = 500;
  p.api().ajax.reload();
  await settle();
  same('a list that cannot be read does not say that the directory is empty', ['Unable to load the list.', true],
    [p.$(TABLE + ' tbody').text(), p.toasts.some(function(toast) { return /The boot directory cannot be read/.test(toast[1]); })]);
  p.fail = 0;
  p.list = [];
  p.api().ajax.reload();
  await settle();
  same('and an empty one does', 'No files in the boot directory.', p.$(TABLE + ' tbody').text());

  // ------------------------------------------------- the user, and the way it opens
  p = await open(pages.view);
  same('settings.view alone: the list, no button row, no dialog and no Select All', [7, 0, 0, 0],
    [p.trs().length, p.$('#bootfiles .btn-actionbox').length, p.$('#bootfiles .modal').length, p.$('#bootfiles .buttons-select-all').length]);
  await p.tick('init.xz');
  same('and a click ticks nothing', [0, []], [p.$(TABLE + ' tr.selected').length, p.errors]);

  p = await open(pages.gone);
  same('a directory that cannot be read: the warning, no table and no request', [1, 0, 0, []],
    [p.$('#kernel-local .alert-warning').filter(function() { return /\/none Check FOG_TFTP_PXE_KERNEL_DIR\.$/.test(p.$(this).text()); }).length,
      p.$(TABLE).length, p.loads.length, p.errors]);

  p = await open(pages.kernel, {twice: true});
  await p.tick('init.xz');
  p.click('#bootfile-keep');
  p.last().reply(200, {msg: 'ok'});
  await settle();
  same('a page that opens by AJAX posts once', 1, p.sent.length);

  console.log(failures ? failures + ' failed' : 'all passed');
  process.exit(failures ? 1 : 0);
}()).catch(function(e) {
  console.log('FAIL: ' + (e && e.stack || e));
  process.exit(1);
});
NODEEOF
