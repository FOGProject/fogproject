#!/bin/bash
#
# Storage Sync > Overview > Background Operations in the browser (#4293).
#
# This EXECUTES fog.syncpath.overview.js with the real fog.common.js, jQuery,
# DataTables and Bootstrap on a DOM (jsdom), on the HTML that
# SyncPathManagement::_operationsOverviewPane() draws and on rows with the keys
# of BackgroundOperationOverview::row(). Only the server is a stand-in. It
# checks that:
#  - the table has the standard toolbar and infinite scroll, no row can be
#    ticked, and the old search field is gone;
#  - the list is asked for when the tab opens, once, and not before;
#  - each cell shows its text, as text, or a dash;
#  - dates and generations sort by value, an empty one first;
#  - Operation and Status filter alone, together and with the search, also the
#    rows that infinite scroll did not draw;
#  - the poll keeps the search, the filters, the sort and the place, and asks
#    for nothing while the tab is closed, a read runs or the page is gone;
#  - a load that fails says so in the table only, and Refresh says that it loads;
#  - the text about cut rows shows only when the answer says so.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node, php or jsdom missing the test FAILS if CI is
# set, and prints SKIP otherwise.
#
# Usage: bash tests/syncpath-operations-table-js.test.sh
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

FOG_TEST_ROOT="$ROOT" php >"$WORK/page.json" 2>"$WORK/errors" <<'PHPEOF'
<?php
require_once getenv('FOG_TEST_ROOT') . '/tests/lib/fog-test-harness.php';
FogTestHarness::boot('syncpath-operations-table-js');
FogTestHarness::fakeDb();
$user = (new \FOG\Items\User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic('Authorization', '_permCache', [
    3 => ['syncpath.view', 'remoteserver.view', 'image.view', 'storagegroup.view', 'storagenode.view']
]);
$call = static function (string $class, string $name, ?object $on, array $args) {
    $method = new \ReflectionMethod($class, $name);
    if (PHP_VERSION_ID < 80100) {
        $method->setAccessible(true);
    }
    return $method->invokeArgs($on, $args);
};
$page = (new \ReflectionClass(\FOG\Pages\SyncPathManagement::class))->newInstanceWithoutConstructor();
ob_start();
$call(\FOG\Pages\SyncPathManagement::class, '_operationsOverviewPane', $page, [\FOG\Util\BackgroundOperationOverview::operations()]);
$out = [
    'html' => (string)ob_get_clean(),
    'blank' => $call(\FOG\Util\BackgroundOperationOverview::class, 'row', null, [[]])
];
while (ob_get_level()) {
    ob_end_clean();
}
echo json_encode($out);
FogTestHarness::markVerdict();
PHPEOF

grep -q 'syncpath-operations-pane' "$WORK/page.json" || {
    echo "FAIL: SyncPathManagement drew no tab"
    cat "$WORK/errors"
    exit 1
}

node - "$ROOT" "$WORK/page.json" <<'NODEEOF'
const fs = require('fs');
const path = require('path');
const [ROOT, PAGE] = process.argv.slice(2);
const JSDIR = path.join(ROOT, 'packages/web/management/js');

const jsdom = require(ROOT + '/tests/lib/find-jsdom.js')(ROOT);
if (!jsdom) {
  console.log((process.env.CI ? 'FAIL' : 'SKIP') + ': jsdom is not installed');
  process.exit(process.env.CI ? 1 : 0);
}
const drawn = JSON.parse(fs.readFileSync(PAGE, 'utf8'));

let failures = 0;
function same(name, want, got) {
  if (JSON.stringify(want) === JSON.stringify(got)) {
    console.log('ok  ' + name);
    return;
  }
  console.log('FAIL: ' + name + '\n      got  ' + JSON.stringify(got) + '\n      want ' + JSON.stringify(want));
  failures++;
}
const settle = function() {
  return new Promise(function(done) { setTimeout(done, 30); });
};
const LOADING = 'Loading background operations…';
const FAIL = 'Unable to load background operations.';
const EMPTY = 'No background operations are visible.';
const NO_MATCH = 'No background operations match.';
const CUT = 'Showing up to 1000 rows per operation. Metadata limits may leave some states unknown.'
  + ' Filters apply to the displayed snapshot.';
const COLUMNS = ['Operation', 'Source', 'Destination', 'Image', 'Recorded Generation', 'Current Local Generation',
  'Status', 'Requested', 'Automatic', 'Last Attempt', 'Last Success', 'Details'];
const TABLE = '#syncpath-operations-table';
const SYNC = 'remote-image-sync';
const CHECK = 'image-verification';

/** A row as BackgroundOperationOverview::snapshot() makes it. */
const row = function(operation, more) {
  return Object.assign({operation: operation}, drawn.blank, more);
};
/** The two dates of a row: the stored value and the text of it. */
const at = function(stored, shown) {
  return {lastAttempt: stored, lastAttempt__display: shown, lastSuccess: stored, lastSuccess__display: shown};
};
const FULL = row(SYNC, {
  source: 'Source A', sourceGroup: 'Default', configuredSource: 'Main', destination: 'Node $& 1', group: 'Archive',
  configuredPool: 'Pool #2', image: 'win11', targetImage: 'win11-copy', sourceGeneration: 12, targetGeneration: 0,
  status: 'failed', message: 'It stopped.', recordedAt: '2026-12-01 1:00:00 AM CST', requested: true, automatic: false,
  enabled: false, unreachableSince: '2026-12-02 2:00:00 AM CST', sourceError: 'No route.',
  lastAttempt: '2026-12-29 05:46:16', lastAttempt__display: '2026-12-29 5:46:16 AM CST',
  lastSuccess: '2026-12-28 17:00:00', lastSuccess__display: '2026-12-28 5:00:00 PM CST'
});
// As text, 11:46 AM is before 5:46 AM, 1:00 PM before both, and 100 before 9.
const ROWS = [
  row(CHECK, Object.assign({image: 'evening', status: 'verified', sourceGeneration: 100, targetGeneration: 100},
    at('2026-12-29 13:00:00', '2026-12-29 1:00:00 PM CST'))),
  row(CHECK, Object.assign({image: 'win11-fostest', status: 'failed', sourceGeneration: 9, targetGeneration: 9},
    at('2026-12-29 11:46:16', '2026-12-29 11:46:16 AM CST'))),
  row(CHECK, {image: 'never', status: 'notverified'}),
  row(SYNC, Object.assign({image: 'win11-split', status: 'failed', sourceGeneration: 0, targetGeneration: 0},
    at('2026-12-29 05:46:16', '2026-12-29 5:46:16 AM CST')))
];
const ALL = ['evening', 'win11-fostest', 'never', 'win11-split'];

/** The Overview page. The test answers each request for the list, which is in
 *  page.lists. opts.layout holds back the saved layout: see page.layout. */
function open(opts) {
  opts = opts || {};
  const dom = new jsdom.JSDOM('<!doctype html><body>'
    + '<input type="hidden" id="pageLength" value="10"><input type="hidden" id="scrollMode" value="infinite">'
    + '<div class="nav nav-tabs" role="tablist"><button class="nav-link active" id="syncpath-storage-tab" type="button"'
    + ' data-bs-toggle="tab" data-bs-target="#syncpath-storage-pane"></button><button class="nav-link"'
    + ' id="syncpath-operations-tab" type="button" data-bs-toggle="tab" data-bs-target="#syncpath-operations-pane">'
    + '</button></div><div class="tab-content"><div class="tab-pane active" id="syncpath-storage-pane"></div>'
    + drawn.html + '</div></body>', {
    runScripts: 'outside-only',
    pretendToBeVisual: true,
    virtualConsole: new jsdom.VirtualConsole(),
    url: 'https://fog.example/fog/management/index.php?node=syncpath&sub=overview'
  });
  const win = dom.window;
  win.Pace = {track: function(fn) { fn(); }, ignore: function(fn) { fn(); }};
  const run = function(rel) {
    win.eval(fs.readFileSync(path.join(JSDIR, rel), 'utf8'));
  };
  ['jquery.min.js', 'bootstrap5.bundle.min.js', 'moment.min.js', 'datatables.min.js', 'dataTables.dateTime.min.js',
    'fog/fog.conditional.fields.js', 'fog/fog.common.js', 'fog/fog.overview.js'].forEach(run);
  win.document.dispatchEvent(new win.Event('DOMContentLoaded'));
  const $ = win.$;
  const page = {win: win, $: $, lists: [], toasts: [], errors: [], polls: []};
  win.addEventListener('error', function(e) { page.errors.push(e.message); });
  win.alert = function(text) { page.toasts.push(['alert', text]); };
  $.fx.off = true;
  $.notify = function(title, text, type) { page.toasts.push([title, text, type]); };
  $.ajaxTransport('+*', function(request) {
    return {
      send: function(headers, complete) {
        const reply = function(status, answer) {
          complete(status, status ? 'x' : 'error',
            {text: typeof answer === 'string' ? answer : JSON.stringify(answer)}, 'Content-Type: application/json');
        };
        if (/[?&]node=syncpath&sub=getOverviewBackgroundOperations(&|$)/.test(request.url)) {
          page.lists.push({type: request.type.toUpperCase(), reply: reply});
        } else if (opts.layout && request.url.includes('syncpath-operations-table')) {
          page.layout = function() { reply(200, {}); };
        } else {
          reply(200, {});
        }
      },
      abort: function() {}
    };
  });
  win.setInterval = function(fn, ms) {
    page.polls.push({fn: fn, ms: ms});
    return 0;
  };
  run('fog/syncpath/fog.syncpath.overview.js');
  page.show = function(tab) { $('#syncpath-' + tab + '-tab').tab('show'); };
  page.poll = function() {
    page.polls.filter(function(p) { return p.ms === 60000; }).forEach(function(p) { p.fn(); });
  };
  page.answer = function(rows, truncated, summary) {
    if (!summary) {
      summary = {};
      Object.keys($('#syncpath-operations-pane').data('i18n').operations).forEach(function(operation) {
        summary[operation] = {counts: {queued: null, running: null, completed: null, failed: null}, nextPlannedCheck: null};
      });
    }
    page.lists[page.lists.length - 1].reply(200, {rows: rows, truncated: !!truncated, summary: summary});
    return settle();
  };
  page.fail = function(status, body) {
    page.lists[page.lists.length - 1].reply(status, body);
    return settle();
  };
  page.table = function() { return $(TABLE).DataTable(); };
  page.trs = function() { return $(TABLE + ' tbody tr').toArray(); };
  page.cells = function(tr) {
    return $(page.trs()[tr]).children('td').toArray().map(function(td) { return td.textContent; });
  };
  page.images = function() {
    return page.trs().map(function(tr) { return $(tr).children('td').eq(COLUMNS.indexOf('Image')).text(); });
  };
  page.says = function() { return $(TABLE + ' tbody').text(); };
  page.status = function() { return $('#syncpath-operations-pane p[role="status"]').text(); };
  page.toolbar = function() { return $('.fog-dt-toolbar .dt-button, .fog-dt-toolbar .btn').toArray(); };
  page.refresh = function() {
    page.toolbar().filter(function(b) { return $(b).text().trim() === 'Refresh'; })[0].click();
  };
  page.sort = function(title) {
    page.table().column(COLUMNS.indexOf(title)).header().click();
    return settle();
  };
  page.search = function(text) {
    $('#syncpath-operations-pane .dt-search input').val(text).trigger('input');
    return settle();
  };
  page.choose = function(select, value) {
    $('#syncpath-operations-' + select).val(value).trigger('change');
    return settle();
  };
  page.options = function() {
    return $('#syncpath-operations-status option').toArray().map(function(o) { return o.value; });
  };
  return page;
}
/** The page with the tab open and its first answer. */
async function loaded(rows, truncated) {
  const p = open();
  await settle();
  p.show('operations');
  await settle();
  await p.answer(rows || ROWS, truncated);
  return p;
}

(async function() {
  // ------------------------------------------------------------------ the load
  let p = open();
  await settle();
  p.poll();
  await settle();
  same('the page asks for no list while the tab is closed', 0, p.lists.length);
  p.show('operations');
  await settle();
  same('opening the tab asks once', [1, 'GET'], [p.lists.length, (p.lists[0] || {}).type]);
  same('the table says that it loads', LOADING, p.says());
  p.poll();
  p.show('storage');
  p.show('operations');
  await settle();
  same('nothing asks again while the list loads', 1, p.lists.length);
  await p.answer(ROWS);
  same('the order is that of the server', ALL, p.images());
  p.show('storage');
  p.poll();
  await settle();
  same('a closed tab does not poll', 1, p.lists.length);
  p.show('operations');
  await settle();
  same('opening the tab again reads it again', [2, ALL], [p.lists.length, p.images()]);
  await p.answer(ROWS);
  p.poll();
  await settle();
  same('an open tab polls each minute', 3, p.lists.length);
  await p.answer(ROWS);
  p.$('#syncpath-operations-pane').remove();
  p.poll();
  await settle();
  same('a page that is gone does not', 3, p.lists.length);

  p = open({layout: true});
  await settle();
  p.show('operations');
  p.show('storage');
  p.show('operations');
  p.poll();
  await settle();
  same('nothing is asked before the saved layout is here', 0, p.lists.length);
  p.layout();
  await settle();
  same('and then the list is asked once', 1, p.lists.length);

  // ----------------------------------------------------------------- the table
  p = await loaded();
  same('the twelve columns', COLUMNS, p.table().columns().header().toArray().map(function(th) {
    return p.$(th).text().trim();
  }));
  const words = p.toolbar().map(function(b) { return p.$(b).text().trim(); });
  same('the toolbar has Column Visibility and Refresh, and nothing that ticks', [true, true, false],
    [words.includes('Column Visibility'), words.includes('Refresh'), words.some(function(w) { return /Select/.test(w); })]);
  same('the search of the table is the only one', [1, 0],
    [p.$('#syncpath-operations-pane .dt-search input').length, p.$('#syncpath-operations-search').length]);
  same('the two selects have their labels', ['Operation', 'Status'], ['type', 'status'].map(function(select) {
    return p.$('#syncpath-operations-' + select).length && p.$('label[for="syncpath-operations-' + select + '"]').text();
  }));
  same('the classes, and no box of our own around it', [true, 0], [
    p.$(TABLE).is('.display.table.table-bordered.table-striped'), p.$(TABLE).parents('.table-responsive').length]);
  same('it uses infinite scroll, and its cells are cut to one line', [true, true],
    [!!p.table().settings()[0].oScroller, p.$(TABLE).hasClass('fog-table-clip')]);
  p.$(TABLE + ' tbody td')[0].click();
  same('no row can be ticked', 0, p.table().rows({selected: true}).count());

  // ----------------------------------------------------------------- the cells
  p = await loaded([FULL, row(CHECK, {}), row(CHECK, {destination: 'Node 2', group: 'Node 2', enabled: false})]);
  same('a row with all fields', ['Remote Image Synchronization',
    'Source A · Default · Configured source: Main · Disabled · Unreachable since 2026-12-02 2:00:00 AM CST',
    'Node $& 1 · Archive · Configured target pool: Pool #2', 'win11 → win11-copy', '12', '0', 'Failed', 'Yes', 'No',
    '2026-12-29 5:46:16 AM CST', '2026-12-28 5:00:00 PM CST',
    'Recorded 2026-12-01 1:00:00 AM CST No route. It stopped.'], p.cells(0));
  same('a row with none', ['Image Integrity Verification', '—', '—', '—', '—', '—', '—', '—', '—', '—', '—', '—'],
    p.cells(1));
  same('a disabled row with no source says so in its destination', ['—', 'Node 2 · Disabled'], p.cells(2).slice(1, 3));
  const evil = {};
  ['source', 'sourceGroup', 'configuredSource', 'destination', 'group', 'configuredPool', 'image', 'targetImage',
    'recordedAt', 'unreachableSince', 'sourceError', 'message', 'lastAttempt__display', 'lastSuccess__display',
    'sourceGeneration', 'targetGeneration'].forEach(function(key) { evil[key] = '<b>' + key + '</b>'; });
  p = await loaded([row(SYNC, evil)]);
  same('no value is markup', 0, p.$(TABLE + ' tbody b').length);
  same('it shows as text', [], Object.keys(evil).filter(function(key) {
    return !p.cells(0).join(' ').includes('<b>' + key + '</b>');
  }));
  await p.search('<b>image</b>');
  same('and the search finds it', 1, p.table().rows({search: 'applied'}).count());

  // ------------------------------------------------------------------ the sort
  for (const title of ['Last Attempt', 'Last Success', 'Recorded Generation', 'Current Local Generation']) {
    p = await loaded();
    await p.sort(title);
    same(title + ' sorts by value, an empty one first', ['never', 'win11-split', 'win11-fostest', 'evening'], p.images());
    await p.sort(title);
    same('and the other way', ['evening', 'win11-fostest', 'win11-split', 'never'], p.images());
  }

  // --------------------------------------------------------------- the filters
  p = await loaded();
  const every = p.options().length;
  await p.choose('type', CHECK);
  same('Operation alone', ['evening', 'win11-fostest', 'never'], p.images());
  same('the statuses follow the operation', [true, true],
    [p.options().length < every, p.options().slice(1).every(function(o) { return o.indexOf(CHECK + ':') === 0; })]);
  await p.choose('status', CHECK + ':failed');
  same('with Status', ['win11-fostest'], p.images());
  await p.choose('type', SYNC);
  same('a status of another operation is cleared', ['', ['win11-split']],
    [p.$('#syncpath-operations-status').val(), p.images()]);
  await p.choose('type', '');
  same('all operations again', [every, ALL], [p.options().length, p.images()]);
  await p.choose('status', SYNC + ':failed');
  same('Status alone', ['win11-split'], p.images());
  await p.choose('status', '');
  await p.search('win11');
  same('the search alone', ['win11-fostest', 'win11-split'], p.images());
  await p.choose('type', CHECK);
  same('the search with Operation', ['win11-fostest'], p.images());
  await p.choose('status', CHECK + ':verified');
  same('the three together match nothing', NO_MATCH, p.says());
  await p.choose('status', '');
  await p.choose('type', '');
  await p.search('5:46:16 AM');
  same('the search reads a date as it shows', ['win11-split'], p.images());

  const many = Array.from({length: 1000}, function(v, i) {
    return row(i === 999 ? SYNC : CHECK, {image: 'image ' + i, status: 'failed'});
  });
  p = await loaded(many);
  same('the last of many rows is not drawn', null, p.table().row(999).node());
  await p.choose('type', SYNC);
  same('and the filter finds it', ['image 999'], p.images());
  p.$('body').append('<table id="other"><thead><tr><th>A</th></tr></thead><tbody><tr><td>1</td></tr></tbody></table>');
  same('another table is not filtered', 1, p.$('#other').DataTable().rows({search: 'applied'}).count());

  // ------------------------------------------------------------------ the poll
  p = await loaded();
  await p.search('win11');
  await p.choose('type', CHECK);
  await p.sort('Last Attempt');
  p.poll();
  await settle();
  same('the rows stay while it reads', ['win11-fostest'], p.images());
  await p.answer(ROWS.concat(row(CHECK, {image: 'win11-new', status: 'pending'}), row(SYNC, {image: 'win11-other'})));
  same('the new rows come with the same search, filter and sort', [['win11-new', 'win11-fostest'], 'win11', CHECK],
    [p.images(), p.table().search(), p.$('#syncpath-operations-type').val()]);
  p = await loaded(many);
  p.table().page(1).draw(false);
  const start = p.table().page.info().start;
  p.poll();
  await settle();
  await p.answer(many);
  same('and in the same place', [true, start], [start > 0, p.table().page.info().start]);

  // ------------------------------------------------------- failures and Refresh
  p = open();
  await settle();
  p.show('operations');
  await settle();
  await p.fail(500, {});
  same('a first load that fails says so', FAIL, p.says());
  p.refresh();
  same('Refresh asks, and says that it loads', [2, LOADING], [p.lists.length, p.says()]);
  await p.answer(ROWS, true);
  same('and shows the rows', [ALL, CUT], [p.images(), p.status()]);
  p.poll();
  await p.fail(500, {error: 'No'});
  same('a poll that fails empties the table and says so', [FAIL, 0, ''], [p.says(), p.table().rows().count(), p.status()]);
  p.poll();
  same('the next one says that it loads', LOADING, p.says());
  await p.fail(0, null);
  same('no answer at all', FAIL, p.says());
  p.poll();
  await p.fail(200, '<html>');
  same('an answer that is not JSON', FAIL, p.says());
  p.poll();
  await p.answer(ROWS);
  same('a later good load shows the rows', ALL, p.images());
  p.refresh();
  p.refresh();
  same('a second Refresh stops the first, and still says that it loads', LOADING, p.says());
  p.poll();
  same('and no poll joins it', 8, p.lists.length);
  await p.answer(ROWS);
  same('each row shows once', ALL, p.images());
  same('no toast and no alert', [], p.toasts);

  // ----------------------------------------------------------------- the texts
  p = await loaded([]);
  same('a list with no rows', [EMPTY, ''], [p.says(), p.status()]);
  p.refresh();
  same('Refresh does not say that it is empty', LOADING, p.says());
  await p.answer(ROWS, true);
  same('the text about cut rows', CUT, p.status());
  p.poll();
  await p.answer(ROWS);
  same('goes away with an answer that is not cut', '', p.status());
  p.poll();
  await p.answer(ROWS.concat(row('gone-operation', {image: 'x'})));
  same('a row of an operation that the page does not know is left out', ALL, p.images());
  same('no error on the page', [], p.errors);

  // An authorized empty bucket is zero. Unknown capability and a missing
  // plan read as Not available. State and search filters affect rows only.
  p.poll();
  await p.answer(ROWS, false, {
    [SYNC]: {counts: {queued: 0, running: 2, completed: 1, failed: 0}, nextPlannedCheck: null},
    [CHECK]: {counts: {queued: 1, running: null, completed: 0, failed: 0}, nextPlannedCheck: '2026-12-30 10:00 CST'}
  });
  const summaries = function() {
    return p.$('#syncpath-operations-summary tbody tr').toArray().map(function(tr) {
      return p.$(tr).children('td').toArray().map(function(cell) { return cell.textContent; });
    });
  };
  same('P1-07 counts and time distinguish zero from unavailable',
    [['0', '2', '1', '0', 'Not available'], ['1', 'Not available', '0', '0', '2026-12-30 10:00 CST']], summaries());
  await p.choose('type', CHECK);
  await p.search('missing');
  same('P1-06 only the operation filter changes the summary',
    [['1', 'Not available', '0', '0', '2026-12-30 10:00 CST']], summaries());
  p.poll();
  const revoked = p.lists[p.lists.length - 1];
  await p.fail(403, {});
  revoked.reply(200, {rows: ROWS, summary: {}});
  await settle();
  same('P1-07 denied refresh clears the summary and options, including after a late success',
    [[], true, [''], 0], [summaries(), p.$('#syncpath-operations-summary').prop('hidden'), p.options(), p.table().rows().count()]);
  p.poll();
  await p.answer([ROWS[0]], false, {
    [CHECK]: {counts: {queued: 0, running: null, completed: 1, failed: 0}, nextPlannedCheck: null}
  });
  same('P1-05 a partial permission change restores only authorized operation options',
    ['', CHECK], p.$('#syncpath-operations-type option').toArray().map(function(option) { return option.value; }));

  console.log(failures ? failures + ' failed' : 'all passed');
  process.exit(failures ? 1 : 0);
}()).catch(function(e) {
  console.log('FAIL: ' + (e && e.stack || e));
  process.exit(1);
});
NODEEOF
