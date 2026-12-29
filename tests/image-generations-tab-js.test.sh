#!/bin/bash
#
# The Generations tab of an image in the browser (#4209).
#
# This EXECUTES fog.image.edit.js with the real fog.common.js, jQuery,
# DataTables and Bootstrap on a DOM (jsdom), on the HTML that
# ImageManagement::imageGenerations() draws. Only the server is a stand-in. It
# checks that:
#  - the first opening of the tab makes both tables, a later one loads them
#    again, and a list that cannot be read says so;
#  - no row has a button or a field, and a label or a message with a tag is text;
#  - generations, sizes and dates sort by value;
#  - each button is on only for the rows that it applies to, and says why not;
#  - a pending or a deleting row never keeps a tick, also after Select All;
#  - each user gets the ticks and the buttons that they may use;
#  - each dialog posts what it says, and its Cancel posts nothing;
#  - several rows go one at a time: a refusal does not stop the next one, and no
#    answer, Cancel and Esc stop the rest;
#  - both tables load again after an action, and the page does not.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node, php or jsdom missing the test FAILS if CI is
# set, and prints SKIP otherwise.
#
# Usage: sh tests/image-generations-tab-js.test.sh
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
FogTestHarness::boot('image-generations-tab-js');
FogTestHarness::fakeDb();
$user = (new \FOG\Items\User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic('FOGBase', '_settingsFileChecked', true);
/** The tab for a user. $global is the setting, $keep the number of the image itself. */
$draw = static function (array $perms, string $global = '3', ?string $keep = null): string {
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    FogTestHarness::setStatic('FOGBase', '_settingsCache', [
        'IMAGEARCHIVEGENERATIONS' => ['value' => $global, 'ts' => time()]
    ]);
    $class = new \ReflectionClass(\FOG\Pages\ImageManagement::class);
    $page = $class->newInstanceWithoutConstructor();
    $obj = $class->getProperty('obj');
    if (PHP_VERSION_ID < 80100) {
        $obj->setAccessible(true);
    }
    $obj->setValue($page, (new \FOG\Items\Image())->set('id', 7)->set('archiveKeep', $keep));
    ob_start();
    $page->imageGenerations();
    return (string)ob_get_clean();
};
$out = [
    'all' => $draw(['*']),
    'delete' => $draw(['image.view', 'image.delete']),
    'create' => $draw(['image.view', 'image.create']),
    'edit' => $draw(['image.view', 'image.edit']),
    'view' => $draw(['image.view']),
    'off' => $draw(['*'], '0'),
    'offImage' => $draw(['*'], '3', '0')
];
while (ob_get_level()) {
    ob_end_clean();
}
echo json_encode($out);
PHPEOF

grep -q 'image-generations-table' "$WORK/pages.json" || {
    echo "FAIL: ImageManagement drew no tab"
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
const LOAD_FAIL = 'Unable to load the generations of this image.';
const GENERATIONS = '#image-generations-table', RESTORES = '#image-restores-table';
const ids = function(names) {
  return names.map(function(name) { return 'image-generation-' + name; });
};

/** A row as generationsPost() sends it. */
const generation = function(number, more) {
  return Object.assign({
    generation: number, state: 'archived', bytes: 1024, size: '1.00 KiB', created: '', createdSort: '',
    'protected': false, label: '', checked: 'manifest', restoreSize: '3.00 GiB'
  }, more);
};
const restore = function(id, more) {
  return Object.assign({
    id: id, generation: 3, imageID: 40 + id, state: 'done', checked: 'manifest', message: '', created: '', createdSort: ''
  }, more);
};
// As text, 100 is before 9, "2.00 MiB" before "900.00 KiB", and 01/02/2027 before 12/05/2026.
const LISTS = {
  generations: [
    generation(9, {bytes: 921600, size: '900.00 KiB', created: '12/05/2026 8:00 am UTC', createdSort: '2026-12-05 08:00:00', label: '<b>nine</b>'}),
    generation(10, {bytes: 2097152, size: '2.00 MiB', created: '01/02/2027 8:00 am UTC', createdSort: '2027-01-02 08:00:00', 'protected': true, checked: 'ingest', restoreSize: ''}),
    generation(100, {bytes: 1024, created: '11/30/2026 8:00 am UTC', createdSort: '2026-11-30 08:00:00', state: 'broken'}),
    generation(101, {bytes: 5000, size: '4.88 KiB', state: 'pending'}),
    generation(102, {state: 'deleting', checked: 'new<i>'}),
    generation(103)
  ],
  restores: [
    restore(1, {generation: 100, message: '<b>late</b>', state: 'failed', imageID: 0, created: '12/05/2026 8:00 am UTC', createdSort: '2026-12-05 08:00:00'}),
    restore(2, {generation: 9, created: '01/02/2027 8:00 am UTC', createdSort: '2027-01-02 08:00:00'}),
    restore(3, {generation: 10, state: 'odd<i>', created: '11/30/2026 8:00 am UTC', createdSort: '2026-11-30 08:00:00'})
  ]
};

/** The edit page of image 7 for one user, with every request that it sends.
 *  opts: hash, closed (the tab stays closed), fail (the status of each load),
 *  lists, layout (hold back the saved layout: see page.layouts), and fade (the
 *  dialogs take a moment to open and to close, as in a browser). */
async function open(html, opts) {
  opts = opts || {};
  const dom = new jsdom.JSDOM('<!doctype html><body>'
    + (opts.fade ? '<style>.modal, .modal-dialog, .modal-backdrop { transition-duration: 0.1s; }</style>' : '')
    + '<input type="hidden" id="pageLength" value="10">'
    + '<div class="modal" id="deleteModal"><button id="confirmDeleteModal">Delete {0} {node}</button></div>'
    + '<ul class="nav nav-tabs"><li><a data-bs-toggle="tab" class="active" href="#image-general">General</a></li>'
    + '<li><a data-bs-toggle="tab" href="#image-generations">Generations</a></li></ul>'
    + '<div class="tab-content"><div class="tab-pane active" id="image-general"></div>'
    + '<div class="tab-pane" id="image-generations">' + html + '</div></div></body>', {
    runScripts: 'outside-only',
    pretendToBeVisual: true,
    virtualConsole: new jsdom.VirtualConsole(),
    url: 'https://fog.example/fog/management/index.php?node=image&sub=edit&id=7' + (opts.hash || '')
  });
  const win = dom.window;
  win.Pace = {track: function(fn) { fn(); }, ignore: function(fn) { fn(); }};
  const run = function(rel) {
    win.eval(fs.readFileSync(path.join(JSDIR, rel), 'utf8'));
  };
  ['jquery.min.js', 'bootstrap5.bundle.min.js', 'moment.min.js', 'datatables.min.js', 'dataTables.dateTime.min.js',
    'fog/fog.conditional.fields.js', 'fog/fog.common.js'].forEach(run);
  const $ = win.$;
  // lists is what the server has: a test changes it between two requests.
  const page = {
    win: win, $: $, lists: JSON.parse(JSON.stringify(opts.lists || LISTS)), fail: opts.fail, loads: [], sent: [],
    toasts: [], reloads: 0, errors: [], layouts: []
  };
  win.addEventListener('error', function(e) { page.errors.push(e.message); });
  $.fx.off = true;
  $.fn.slider = function() { return this; };
  $.registerGeneralTab = function() {};
  $.registerAssociationTab = function() { return {}; };
  $.reloadKeepingToasts = function() { page.reloads++; };
  win.confirm = function() { page.errors.push('window.confirm()'); return true; };
  $.notifyFromAPI = function(answer, jqXHR) { page.toasts.push([jqXHR.status, answer && (answer.msg || answer.error)]); };
  $.notify = function(title, text, type) { page.toasts.push([title, text, type]); };
  $.ajaxTransport('+*', function(request) {
    return {
      send: function(headers, complete) {
        const sub = (/[?&]sub=(\w+)/.exec(request.url) || [])[1] || '';
        const data = Object.fromEntries(new URLSearchParams(request.data || ''));
        const reply = function(status, answer) {
          complete(status, 'x', {text: JSON.stringify(answer)}, 'Content-Type: application/json');
        };
        if (sub === 'generations') {
          page.loads.push([request.type.toUpperCase(), data]);
          setTimeout(function() {
            if (page.fail === 0) {
              complete(0, 'error', {}, '');
            } else if (page.fail) {
              reply(page.fail, {error: 'No <b>such</b> image.'});
            } else {
              reply(200, page.lists);
            }
          }, 1);
          return;
        }
        if (!/generation$/.test(sub)) {
          if (opts.layout && /image-(generations|restores)-table/.test(request.url)) {
            page.layouts.push(function() { reply(200, {}); });
            return;
          }
          reply(200, {});
          return;
        }
        page.sent.push({
          sub: sub, type: request.type.toUpperCase(), data: data, reply: reply,
          drop: function() { complete(0, 'error', {}, ''); }
        });
      },
      abort: function() {}
    };
  });
  run('fog/image/fog.image.edit.js');
  page.api = function(table) { return $(table || GENERATIONS).DataTable(); };
  page.trs = function(table) { return $((table || GENERATIONS) + ' tbody tr').toArray(); };
  page.tr = function(number) { return $(GENERATIONS + ' tbody tr#' + number); };
  // The texts of one column, from the top.
  page.column = function(at, table) {
    return page.trs(table).map(function(tr) { return $(tr).children().eq(at).text(); });
  };
  page.sort = function(at, table, dir) {
    page.api(table).order([at, dir || 'asc']).draw();
    return page.column(at, table);
  };
  page.last = function() { return page.sent[page.sent.length - 1]; };
  page.posts = function() { return page.sent.map(function(one) { return [one.sub, one.data]; }); };
  // A real click: jQuery's trigger() also runs the handlers of a button that is off.
  page.click = function(sel) { $(sel)[0].click(); };
  // Until no dialog opens or closes: Bootstrap drops a close before that, and
  // a busy machine needs longer than settle() for it.
  page.press = async function(name) {
    page.click('#image-generation-' + name);
    await settle();
    const moves = function() {
      return $('.modal').toArray().some(function(el) {
        const modal = win.bootstrap.Modal.getInstance(el);
        return modal && modal._isTransitioning;
      });
    };
    for (let i = 0; i < 500 && moves(); i++) {
      await settle(10);
    }
  };
  page.tick = async function() {
    Array.from(arguments).forEach(function(number) { page.tr(number).children().first().trigger('click'); });
    await settle(10);
  };
  page.ticked = function() {
    return page.api().rows({selected: true}).data().toArray().map(function(row) { return row.generation; });
  };
  // Which of the buttons below the table are on, without their common prefix.
  page.on = function() {
    return $('.btn-actionbox button[id]').toArray().filter(function(b) { return !b.disabled; })
      .map(function(b) { return b.id.replace('image-generation-', ''); });
  };
  page.hint = function(name) { return $('#image-generation-' + name).attr('title'); };
  page.shows = function(name) { return $('#image-generation-' + name + '-modal').hasClass('show'); };
  page.question = function(name) { return $('#image-generation-' + name + '-question').text(); };
  page.leave = async function() {
    $('a[href="#image-general"]').tab('show');
    await settle(10);
  };
  page.enter = async function() {
    $('a[href="#image-generations"]').tab('show');
    await settle();
  };
  await settle(10);
  if (!opts.closed && !opts.hash) {
    await page.enter();
  }
  return page;
}

(async function() {
  const LOAD = ['POST', {imageid: '7'}];

  // ------------------------------------------------------------------- loading
  let p = await open(pages.all, {closed: true});
  same('nothing loads before the tab opens', [0, 0], [p.loads.length, p.$('.dt-container').length]);
  await p.enter();
  same('the first opening makes both tables, each with its own load', [2, [LOAD, LOAD]],
    [p.$('#image-generations .dt-container').length, p.loads]);
  same('with their rows, in the order of the server',
    [['9', '10', '100', '101', '102', '103'], ['100', '9', '10']], [p.column(0), p.column(0, RESTORES)]);
  p.lists.generations.pop();
  p.lists.restores.pop();
  await p.leave();
  await p.enter();
  same('a later opening loads both again', [4, 5, 2], [p.loads.length, p.trs().length, p.trs(RESTORES).length]);
  await settle(200);
  same('and nothing polls', 4, p.loads.length);
  await p.tick(9);
  p.$('a[href="#image-general"]').tab('show');
  p.$('a[href="#image-generations"]').tab('show');
  p.$('a[href="#image-general"]').tab('show');
  p.$('a[href="#image-generations"]').tab('show');
  same('two fast openings: the load that was stopped clears nothing', [8, 5, 2], [p.loads.length, p.trs().length, p.trs(RESTORES).length]);
  await settle(60);
  same('and says nothing, and the tick stays', [5, [], [9]], [p.trs().length, p.toasts, p.ticked()]);

  p = await open(pages.all, {hash: '#image-generations'});
  await settle();
  same('the hash opens the tab and loads both', [true, 2, 6],
    [p.$('#image-generations').hasClass('active'), p.loads.length, p.trs().length]);

  p = await open(pages.all, {layout: true});
  await p.leave();
  await p.enter();
  same('a second opening before the saved layout is here loads nothing, and breaks nothing', [0, 2, []],
    [p.loads.length, p.layouts.length, p.errors]);
  p.layouts.forEach(function(send) { send(); });
  await settle();
  same('then the rows show', [6, 3], [p.trs().length, p.trs(RESTORES).length]);

  p = await open(pages.all, {fail: 403});
  same('a list that cannot be read says so in both tables', [[LOAD_FAIL], [LOAD_FAIL]], [p.column(0), p.column(0, RESTORES)]);
  same('and the user sees the reason', ['HTTP 403 - No <b>such</b> image.', 'HTTP 403 - No <b>such</b> image.'],
    p.toasts.map(function(toast) { return toast[1]; }));
  p.fail = undefined;
  await p.leave();
  await p.enter();
  same('the next opening shows the rows', [6, 3], [p.trs().length, p.trs(RESTORES).length]);
  p.fail = 0;
  await p.leave();
  await p.enter();
  same('with no answer at all the old rows go too', [[LOAD_FAIL], [LOAD_FAIL]], [p.column(0), p.column(0, RESTORES)]);
  p.fail = undefined;
  p.lists = {generations: [], restores: []};
  await p.leave();
  await p.enter();
  same('and an empty list says that again', [['No archived generations.'], ['No restore requests.']],
    [p.column(0), p.column(0, RESTORES)]);

  const none = {generations: [], restores: []};
  p = await open(pages.off, {lists: none});
  same('history off, inherited: the note links to the setting',
    ['No archived generations.Generation history is off. Set IMAGEARCHIVEGENERATIONS under FOG Configuration.',
      '?node=about&sub=settings&search=IMAGEARCHIVEGENERATIONS'],
    [p.column(0)[0], p.$(GENERATIONS + ' tbody a').attr('href')]);
  p = await open(pages.offImage, {lists: none});
  same('history off for this image: a note with no link',
    ['No archived generations.Generation history is off for this image.', 0],
    [p.column(0)[0], p.$(GENERATIONS + ' tbody a').length]);

  // ------------------------------------------------------------------ the cells
  p = await open(pages.all);
  same('a cell for each heading', [6, 6, 6, 6], [
    p.$('#image-generations .dt-scroll-head').first().find('th').length, p.tr(9).children().length,
    p.$(RESTORES + ' thead th').length, p.$(p.trs(RESTORES)[0]).children().length
  ]);
  same('no row has a button or a field', 0, p.$('#image-generations tbody').find('button, input, select, textarea').length);
  same('State, with the badge of a protected row', ['Archived', 'Archived Protected', 'Broken',
    'Waiting to be chunked (full size)', 'Deleting', 'Archived'], p.column(1));
  same('the badge is a badge', 'Protected', p.tr(10).find('.badge').text());
  same('a pending generation shows no size', ['900.00 KiB', '2.00 MiB', '1.00 KiB', '', '1.00 KiB', '1.00 KiB'], p.column(2));
  same('Checked against, and an unknown value as it is', ['recorded manifest', 'no recorded manifest', 'new<i>'],
    [p.column(3)[0], p.column(3)[1], p.column(3)[4]]);
  same('a tag in a label, a message or a state is text', ['<b>nine</b>', '<b>late</b>', 'odd<i>', 0],
    [p.column(5)[0], p.column(4, RESTORES)[0], p.column(2, RESTORES)[2], p.$('#image-generations tbody').find('b, i').length]);
  same('New image is a link, and blank when there is none', ['', '42', '?node=image&sub=edit&id=42'],
    [p.column(1, RESTORES)[0], p.column(1, RESTORES)[1], p.$(p.trs(RESTORES)[1]).find('a').attr('href')]);

  // ----------------------------------------------------------- sorting by value
  p.lists.generations.reverse();
  p.api().ajax.reload();
  await settle();
  same('9, 10 and 100 sort by number', ['9', '10', '100', '101', '102', '103'], p.sort(0));
  same('and down', ['103', '102', '101', '100', '10', '9'], p.sort(0, GENERATIONS, 'desc'));
  p.sort(2);
  same('Size sorts by bytes', ['9', '10'], p.column(0).slice(-2));
  p.sort(4);
  same('Created sorts by time', ['100', '9', '10'], p.column(0).slice(-3));
  same('Restore Requests too', [['9', '10', '100'], ['11/30/2026 8:00 am UTC', '12/05/2026 8:00 am UTC', '01/02/2027 8:00 am UTC']],
    [p.sort(0, RESTORES), p.sort(5, RESTORES)]);

  // ------------------------------------------------ the buttons and the ticked rows
  p = await open(pages.all);
  same('the row of buttons is right after the table', 1,
    p.$(GENERATIONS).closest('.dt-container').nextAll('.btn-actionbox').length);
  same('nothing ticked: every button is off', [], p.on());
  same('and says what to select', ['Select one or more rows first', 'Select one archived generation',
    'Select one or more rows that are not protected', 'Select one or more protected rows', 'Select one row'],
    ['delete', 'restore', 'protect', 'unprotect', 'label'].map(p.hint));
  await p.tick(9);
  same('one archived row', ['delete', 'restore', 'protect', 'label'], p.on());
  await p.tick(103);
  same('two archived rows: no Restore and no Edit label', ['delete', 'protect'], p.on());
  await p.tick(10);
  same('with a protected one: no Delete', ['protect', 'unprotect'], p.on());
  same('and Delete says why', 'A selected generation is protected. Remove the protection first.', p.hint('delete'));
  await p.tick(9, 103);
  same('one protected row', ['restore', 'unprotect', 'label'], p.on());
  await p.tick(10);
  same('with no tick Delete has its first hint again', 'Select one or more rows first', p.hint('delete'));
  await p.tick(100);
  same('one broken row', ['delete', 'protect', 'label'], p.on());
  same('and Restore says why', 'A broken generation cannot be restored.', p.hint('restore'));
  await p.tick(101, 102);
  same('a click on a pending or a deleting row ticks nothing', [100], p.ticked());
  p.click('.buttons-select-all');
  await settle();
  same('Select All leaves them out', [[9, 10, 100, 103], 0], [p.ticked(), p.$('#101.selected, #102.selected').length]);
  p.lists.generations[5].state = 'deleting';
  await p.leave();
  await p.enter();
  same('a row that is deleting after a load loses its tick, the others keep it', [9, 10, 100], p.ticked());

  p = await open(pages.all);
  await p.tick(9);
  p.lists.generations[0]['protected'] = true;
  await p.leave();
  await p.enter();
  same('a load that protects the ticked row turns Delete off', [[9], ['restore', 'unprotect', 'label']], [p.ticked(), p.on()]);

  // ------------------------------------------------------------- the permissions
  for (const [perms, buttons] of [['delete', ['delete']], ['create', ['restore']], ['edit', ['protect', 'unprotect', 'label']]]) {
    p = await open(pages[perms]);
    same('only image.' + perms + ': its buttons alone', ids(buttons),
      p.$('.btn-actionbox button[id]').toArray().map(function(b) { return b.id; }));
    await p.tick(9);
    same('and they follow the tick', [[9], buttons.filter(function(name) { return name !== 'unprotect'; })], [p.ticked(), p.on()]);
  }
  p = await open(pages.view);
  same('image.view alone: both tables, no button row, no dialog and no Select All', [6, 3, 0, 0, 0],
    [p.trs().length, p.trs(RESTORES).length, p.$('.btn-actionbox').length, p.$('#image-generations .modal').length,
      p.$('.buttons-select-all').length]);
  await p.tick(9);
  same('and a click ticks nothing', 0, p.$('tr.selected').length);
  p = await open(pages.all);
  p.$(p.trs(RESTORES)[0]).children().first().trigger('click');
  same('a restore request is never ticked', 0, p.$(RESTORES + ' tr.selected').length);

  // --------------------------------------------------------------------- Delete
  p = await open(pages.all);
  await p.tick(9);
  await p.press('delete');
  same('the dialog names one generation', [true, 'Delete generation 9 of this image? It cannot be restored afterward.'],
    [p.shows('delete'), p.question('delete')]);
  await p.press('delete-cancel');
  same('Cancel posts nothing', [false, 0, [9]], [p.shows('delete'), p.sent.length, p.ticked()]);
  await p.tick(100, 103);
  await p.press('delete');
  same('and several', 'Delete generations 9, 100, 103 of this image? They cannot be restored afterward.', p.question('delete'));
  p.click('#image-generation-delete-confirm');
  p.click('#image-generation-delete-confirm');
  same('one request at a time', [['deletegeneration', {generation: '9', imageid: '7'}]], p.posts());
  same('every button is off meanwhile', [], p.on());
  p.last().reply(202, {msg: 'Deletion of generation 9 requested.'});
  // Another page that loads during the run brings its own ID.
  p.win.Common.id = '99';
  p.last().reply(409, {error: 'A restore of this generation is queued or running.'});
  p.lists.generations[0].state = p.lists.generations[5].state = 'deleting';
  p.last().reply(202, {msg: 'Deletion of generation 103 requested.'});
  await settle();
  same('a refusal does not stop the next one, and each post is for this image',
    [['9', '7'], ['100', '7'], ['103', '7']], p.posts().map(function(post) { return [post[1].generation, post[1].imageid]; }));
  same('each answer shows', [[202, 'Deletion of generation 9 requested.'], [409, 'A restore of this generation is queued or running.'],
    [202, 'Deletion of generation 103 requested.']], p.toasts);
  same('the dialog closes, both tables load again, and the page does not', [false, 4, 0],
    [p.shows('delete'), p.loads.length, p.reloads]);
  same('the refused row keeps its tick', [[100], ['delete', 'protect', 'label']], [p.ticked(), p.on()]);
  await p.press('delete');
  same('the dialog works again', [true, false], [p.shows('delete'), p.$('#image-generation-delete-confirm').prop('disabled')]);
  same('and the dialog that deletes the image was never used', [false, 'Delete {0} {node}'],
    [p.$('#deleteModal').hasClass('show'), p.$('#confirmDeleteModal').text()]);

  // No answer: status 0.
  p = await open(pages.all);
  await p.tick(9, 100, 103);
  await p.press('delete');
  p.click('#image-generation-delete-confirm');
  p.last().reply(202, {msg: 'ok'});
  p.last().drop();
  await settle();
  same('after no answer nothing more goes out', ['9', '100'], p.posts().map(function(post) { return post[1].generation; }));
  same('the page says so once', 1, p.toasts.filter(function(toast) { return toast[1] === NO_ANSWER; }).length);
  same('and the tables load again', [4, [100, 103]], [p.loads.length, p.ticked()]);

  // Esc, and Cancel, during a run.
  for (const how of ['Esc', 'Cancel']) {
    p = await open(pages.all);
    await p.tick(9, 100, 103);
    await p.press('delete');
    p.click('#image-generation-delete-confirm');
    // A browser sends no key to a button that is off, so the focus must move.
    same('during a run the focus is on Cancel, which works', ['image-generation-delete-cancel', false],
      [p.win.document.activeElement.id, p.win.document.activeElement.disabled]);
    if (how === 'Esc') {
      p.win.document.activeElement.dispatchEvent(new p.win.KeyboardEvent('keydown', {key: 'Escape', bubbles: true}));
    } else {
      p.click('#image-generation-delete-cancel');
    }
    await settle();
    same(how + ' closes the dialog, and the buttons wait for the open request', [false, [], 2], [p.shows('delete'), p.on(), p.loads.length]);
    p.last().reply(202, {msg: 'ok'});
    await settle();
    same('no more posts go out after ' + how + ', and the tables load again', [1, 4], [p.sent.length, p.loads.length]);
    same('the rows that were not sent keep their tick', [100, 103], p.ticked());
    same('with no message of its own', 0, p.toasts.filter(function(toast) { return toast[1] === NO_ANSWER; }).length);
  }

  // -------------------------------------------------------- Protect and Unprotect
  p = await open(pages.all);
  await p.tick(9, 10);
  p.click('#image-generation-protect');
  same('Protect posts only the row that is not protected', [['updategeneration', {generation: '9', imageid: '7', 'protected': '1'}]], p.posts());
  same('its buttons are off while it runs', [], p.on());
  p.last().reply(200, {msg: 'Generation 9 updated.'});
  await settle();
  same('one post, no dialog, and both tables load again', [1, 0, 4], [p.sent.length, p.$('.modal.show').length, p.loads.length]);
  same('the ticks go', [], p.ticked());
  await p.tick(9, 10);
  p.click('#image-generation-unprotect');
  p.last().reply(200, {msg: 'ok'});
  await settle();
  same('Unprotect posts only the protected row', ['updategeneration', {generation: '10', imageid: '7', 'protected': '0'}], p.posts()[1]);
  same('and no other', 2, p.sent.length);

  // The example of the issue: unprotect, tick both again, delete both.
  p = await open(pages.all, {lists: {generations: [generation(3, {'protected': true}), generation(4)], restores: []}});
  await p.tick(3, 4);
  same('3 is protected: Delete is off', false, p.on().includes('delete'));
  p.click('#image-generation-unprotect');
  p.lists.generations[0]['protected'] = false;
  p.last().reply(200, {msg: 'ok'});
  await settle();
  await p.tick(3, 4);
  await p.press('delete');
  p.click('#image-generation-delete-confirm');
  p.last().reply(202, {msg: 'ok'});
  p.last().reply(202, {msg: 'ok'});
  await settle();
  same('then one dialog deletes both', ['3', '3', '4'], p.posts().map(function(post) { return post[1].generation; }));

  // -------------------------------------------------------------------- Restore
  p = await open(pages.all);
  await p.tick(9);
  await p.press('restore');
  same('the dialog names the generation and the space',
    [true, 'Restore generation 9 as a new image? It needs about 3.00 GiB free on the storage node.'], [p.shows('restore'), p.question('restore')]);
  await p.press('restore-cancel');
  same('Cancel posts nothing', [false, 0], [p.shows('restore'), p.sent.length]);
  await p.tick(9, 10);
  await p.press('restore');
  same('with no known size it only asks', 'Restore generation 10 as a new image?', p.question('restore'));
  p.click('#image-generation-restore-confirm');
  p.click('#image-generation-restore-confirm');
  same('Restore posts once', [['restoregeneration', {generation: '10', imageid: '7'}]], p.posts());
  p.lists.restores.push(restore(4, {generation: 10, state: 'queued'}));
  p.last().reply(202, {msg: 'Restore requested.'});
  await settle();
  same('the message shows, the dialog closes, and the request is in the list',
    [[[202, 'Restore requested.']], false, 4, 'Queued'],
    [p.toasts, p.shows('restore'), p.trs(RESTORES).length, p.column(2, RESTORES)[3]]);

  // ----------------------------------------------------------------- Edit label
  p = await open(pages.all);
  const field = '#image-generation-label-text';
  await p.tick(9);
  await p.press('label');
  same('the dialog holds the label of the row', [true, '<b>nine</b>', '255', '', 0],
    [p.shows('label'), p.$(field).val(), p.$(field).attr('maxlength'), p.$(field).attr('name'), p.$(field).closest('form').length]);
  await p.press('label-cancel');
  same('Cancel posts nothing', [false, 0], [p.shows('label'), p.sent.length]);
  await p.press('label');
  p.$(field).val('before the update');
  p.click('#image-generation-label-confirm');
  same('Save posts the label', [['updategeneration', {generation: '9', imageid: '7', label: 'before the update'}]], p.posts());
  p.last().reply(400, {error: 'no'});
  await settle();
  same('a refusal keeps the dialog and the text', [true, 'before the update', false],
    [p.shows('label'), p.$(field).val(), p.$('#image-generation-label-confirm').prop('disabled')]);
  p.$(field).val('');
  p.click('#image-generation-label-confirm');
  same('an empty text goes out, to remove the label', '', p.last().data.label);
  p.last().reply(200, {msg: 'ok'});
  await settle();
  same('and the dialog closes', [false, 2, 0], [p.shows('label'), p.sent.length, p.reloads]);
  same('no error on the page, and no window.confirm()', [], p.errors);

  // ------------------------------------- clicks while a dialog opens or closes
  p = await open(pages.all, {fade: true});
  await p.tick(9, 100, 103);
  p.click('#image-generation-delete');
  let opened = false;
  p.$('#image-generation-delete-modal').on('shown.bs.modal.test', function() { opened = true; });
  p.click('#image-generation-delete-confirm');
  same('a click on Delete while the dialog still opens starts the run', [false, 1], [opened, p.sent.length]);
  await settle(300);
  same('Delete stays off when the dialog is open, and Cancel is on', [true, true, false],
    [opened, p.$('#image-generation-delete-confirm').prop('disabled'), p.$('#image-generation-delete-cancel').prop('disabled')]);
  p.$('#image-generation-delete-confirm').trigger('click');
  same('and a second run does not start', 1, p.sent.length);
  p.click('#image-generation-delete-cancel');
  p.last().reply(202, {msg: 'ok'});
  await settle(300);
  same('so Cancel stops all of it', [1, false], [p.sent.length, p.shows('delete')]);
  p.click('#image-generation-delete');
  await settle(300);
  p.click('#image-generation-delete-confirm');
  same('the next opening works', ['100', 2], [p.last().data.generation, p.sent.length]);

  for (const name of ['restore', 'label']) {
    p = await open(pages.all, {fade: true});
    await p.tick(9);
    p.click('#image-generation-' + name);
    await settle(300);
    p.click('#image-generation-' + name + '-confirm');
    p.last().reply(200, {msg: 'ok'});
    p.click('#image-generation-' + name + '-confirm');
    same(name + ': a click while the dialog closes posts nothing', 1, p.sent.length);
    await settle(300);
    await p.tick(103);
    p.click('#image-generation-' + name);
    await settle(300);
    p.click('#image-generation-' + name + '-confirm');
    same(name + ': the next opening works', '103', p.last().data.generation);
  }

  // The tab opens again during a run, and its load is still open at the end.
  p = await open(pages.all);
  await p.tick(9);
  p.click('#image-generation-protect');
  p.$('a[href="#image-general"]').tab('show');
  p.$('a[href="#image-generations"]').tab('show');
  p.last().reply(200, {msg: 'ok'});
  await settle(60);
  same('a load that was open when the run ended does not tick the row again', [[], 6], [p.ticked(), p.trs().length]);

  process.exit(failures ? 1 : 0);
}()).catch(function(e) {
  console.log('FAIL: ' + (e && e.stack || e));
  process.exit(1);
});
NODEEOF
