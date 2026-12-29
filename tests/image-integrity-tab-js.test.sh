#!/bin/bash
#
# The Integrity tab of an image in the browser (#4224).
#
# This EXECUTES fog.image.edit.js with the real fog.common.js, jQuery,
# DataTables and Bootstrap on a DOM (jsdom), on the HTML that
# ImageManagement::imageIntegrity() draws. Only the server is a stand-in. It
# checks that:
#  - the table has the standard toolbar, and no row can be ticked;
#  - each cell shows its value, badge, message and list of files, as text;
#  - numbers and dates sort by value, and the state by its label;
#  - the text "No storage node ..." shows only after an answer with no rows;
#  - Refresh shows the new state, and a Refresh that fails says so;
#  - Verify Image posts the image, is off meanwhile, and its rows replace the
#    rows of the table, with the same search, sort and page;
#  - a list that was asked before the answer of the post does not replace it.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node, php or jsdom missing the test FAILS if CI is
# set, and prints SKIP otherwise.
#
# Usage: bash tests/image-integrity-tab-js.test.sh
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
FogTestHarness::boot('image-integrity-tab-js');
FogTestHarness::fakeDb();
$user = (new \FOG\Items\User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_registry', null);
$draw = static function (array $perms): string {
    FogTestHarness::setStatic('Authorization', '_permCache', [3 => $perms]);
    $class = new \ReflectionClass(\FOG\Pages\ImageManagement::class);
    $page = $class->newInstanceWithoutConstructor();
    $obj = $class->getProperty('obj');
    if (PHP_VERSION_ID < 80100) {
        $obj->setAccessible(true);
    }
    $obj->setValue($page, (new \FOG\Items\Image())->set('id', 7));
    ob_start();
    $page->imageIntegrity();
    return (string)ob_get_clean();
};
$out = [
    'edit' => $draw(['image.view', 'image.edit']),
    'view' => $draw(['image.view'])
];
while (ob_get_level()) {
    ob_end_clean();
}
echo json_encode($out);
PHPEOF

grep -q 'image-integrity-table' "$WORK/pages.json" || {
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
const settle = function() {
  return new Promise(function(done) { setTimeout(done, 30); });
};
const NONE = 'No storage node is assigned to this image.';
const LOADING = 'Loading...';
const FAIL = 'The list could not be read. Click Refresh to try again.';
const VERIFY = '#image-verify';
const COLUMNS = ['Storage Node', 'Storage Group', 'State', 'Generation', 'Last Attempt', 'Last Success',
  'Last Full Read', 'Duration', 'Problems'];

/** A row as ImageIntegrity::rows() makes it. */
const row = function(id, more) {
  return Object.assign({
    nodeID: id, node: 'n' + id, groupID: 1, group: 'Main', primary: true, master: false, enabled: true,
    state: 'verified', label: 'Verified', requested: false, generation: 5, imageGeneration: 5,
    lastAttempt: '', lastSuccess: '', lastSuccessGeneration: 0, readAt: null, duration: 0,
    failureCount: 0, failures: [], message: '',
    lastAttempt__display: '', lastSuccess__display: '', readAt__display: ''
  }, more);
};
/** The three dates of a row: the stored value and the text of it. */
const at = function(stored, shown) {
  const dates = {};
  ['lastAttempt', 'lastSuccess', 'readAt'].forEach(function(key) {
    dates[key] = stored;
    dates[key + '__display'] = shown;
  });
  return dates;
};
// As text, 100 is before 9, and 01/02/2027 before 12/05/2026.
const ROWS = [
  row(1, Object.assign({master: true, generation: 100, imageGeneration: 100, duration: 10},
    at('2026-12-05 08:00:00', '12/05/2026 8:00 am'))),
  row(2, Object.assign({generation: 9, imageGeneration: 100, state: 'stale', duration: 0,
    message: 'one <b>line</b>\ntwo', wait: 'Waits <i>long</i>'}, at('2027-01-02 08:00:00', '01/02/2027 8:00 am'))),
  row(3, Object.assign({generation: 10, state: 'failed', enabled: false, group: 'R&D', primary: false, duration: 9,
    failureCount: 12, failures: [{path: 'd1/<b>p1</b>.img', problem: 'checksum'}, {path: 'd2.img', problem: 'odd<i>'}]
  }, at('2026-11-30 08:00:00', '11/30/2026 8:00 am'))),
  row(4, {generation: 0, state: 'notverified', failureCount: 1, failures: [{path: 'gone.img', problem: 'missing'}]})
];
const copy = function(value) { return JSON.parse(JSON.stringify(value)); };
/** ROWS after a verify: n3 is disabled, so it keeps its state. */
const pending = function() {
  return copy(ROWS).map(function(r) { return r.enabled ? Object.assign(r, {state: 'pending'}) : r; });
};
const AFTER = ['Pending', 'Pending', 'Failed', 'Pending'];

/** The edit page of image 7 for one user. The test answers each request: the
 *  lists are in page.lists and the posts in page.posts. opts: hash, and layout
 *  (hold back the saved layout: see page.layout). */
function open(html, opts) {
  opts = opts || {};
  const dom = new jsdom.JSDOM('<!doctype html><body>'
    + '<input type="hidden" id="pageLength" value="10">'
    + '<ul class="nav nav-tabs"><li><a data-bs-toggle="tab" class="active" href="#image-general">General</a></li>'
    + '<li><a data-bs-toggle="tab" href="#image-integrity">Integrity</a></li></ul>'
    + '<div class="tab-content"><div class="tab-pane active" id="image-general"></div>'
    + '<div class="tab-pane" id="image-integrity">' + html + '</div></div></body>', {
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
  const page = {win: win, $: $, lists: [], posts: [], toasts: [], errors: []};
  win.addEventListener('error', function(e) { page.errors.push(e.message); });
  $.fx.off = true;
  $.fn.slider = function() { return this; };
  $.registerGeneralTab = function() {};
  $.registerAssociationTab = function() { return {}; };
  $.notifyFromAPI = function(answer, jqXHR) { page.toasts.push([jqXHR.status, answer && (answer.msg || answer.error)]); };
  $.notify = function(title, text, type) { page.toasts.push([title, text, type]); };
  $.ajaxTransport('+*', function(request) {
    return {
      send: function(headers, complete) {
        const sub = (/[?&]sub=(\w+)/.exec(request.url) || [])[1] || '';
        const reply = function(status, answer) {
          complete(status, status ? 'x' : 'error', {text: JSON.stringify(answer)}, 'Content-Type: application/json');
        };
        const sent = {
          type: request.type.toUpperCase(), url: request.url, reply: reply,
          data: Object.fromEntries(new URLSearchParams(request.data || ''))
        };
        if (sub === 'getIntegrityList') {
          page.lists.push(sent);
        } else if (sub === 'verifyimage') {
          page.posts.push(sent);
        } else if (opts.layout && request.url.includes('image-integrity-table')) {
          page.layout = function() { reply(200, {}); };
        } else {
          reply(200, {});
        }
      },
      abort: function() {}
    };
  });
  run('fog/image/fog.image.edit.js');
  page.trs = function() { return $('#image-integrity-table tbody tr').toArray(); };
  page.cell = function(tr, title) {
    return $(page.trs()[tr]).find('td').eq(COLUMNS.indexOf(title));
  };
  page.nodes = function() {
    return page.trs().map(function(tr) { return $(tr).find('td').first().contents().first().text().trim(); });
  };
  page.states = function() {
    return page.trs().map(function(tr) { return $(tr).find('td').eq(2).find('.badge').text(); });
  };
  page.says = function() { return $('#image-integrity-table tbody').text(); };
  page.isOff = function() { return $(VERIFY).prop('disabled'); };
  page.toolbar = function() {
    return $('.fog-dt-toolbar .dt-button, .fog-dt-toolbar .btn').toArray();
  };
  page.refresh = function() {
    page.toolbar().filter(function(b) { return $(b).text().trim() === 'Refresh'; })[0].click();
  };
  // A real click: jQuery's trigger() also runs the handler of a button that is off.
  page.verify = function() { $(VERIFY)[0].click(); };
  page.sort = function(title) {
    $('#image-integrity-table thead th').filter(function() { return $(this).text().trim() === title; })[0].click();
  };
  page.table = function() { return $('#image-integrity-table').DataTable(); };
  page.search = function(text) {
    $('#image-integrity .dt-search input').val(text).trigger('input');
  };
  page.list = function() { return page.lists[page.lists.length - 1]; };
  page.post = function() { return page.posts[page.posts.length - 1]; };
  return page;
}
/** The page with its first answer. */
async function loaded(html, rows, opts) {
  const p = open(html, opts);
  await settle();
  p.list().reply(200, {data: copy(rows || ROWS)});
  await settle();
  return p;
}

(async function() {
  // ------------------------------------------------------------- the first load
  let p = open(pages.edit);
  await settle();
  same('the page asks for the list of the image once', [1, 'GET', true],
    [p.lists.length, (p.list() || {}).type, /[?&]node=image&sub=getIntegrityList&id=7(&|$)/.test((p.list() || {}).url)]);
  same('while it loads, the table says so and Verify Image is on', [LOADING, false], [p.says(), p.isOff()]);
  p.list().reply(200, {data: copy(ROWS)});
  await settle();
  same('the order is that of the server', ['n1', 'n2', 'n3', 'n4'], p.nodes());
  same('the nine columns', COLUMNS,
    p.$('#image-integrity-table thead th').toArray().map(function(th) { return p.$(th).text().trim(); }));
  const words = p.toolbar().map(function(b) { return p.$(b).text().trim(); });
  check('the toolbar has Column Visibility and Refresh, and nothing that ticks',
    words.includes('Column Visibility') && words.includes('Refresh')
      && !words.some(function(w) { return /Select/.test(w); }), words);
  same('and the search', 1, p.$('#image-integrity .dt-search input').length);
  p.cell(0, 'State')[0].click();
  same('no row can be ticked', [0, 0],
    [p.$('#image-integrity-table .select-checkbox').length, p.table().rows({selected: true}).count()]);
  same('only the scroll box of DataTables is around the table', 1,
    p.$('#image-integrity-table').parents('.table-responsive').length);
  same('no cell is cut to one line', [false, 0],
    [p.$('#image-integrity-table').hasClass('fog-table-clip'), p.$('#image-integrity .dt-scroll-body').length]);
  same('the button and its place', ['Verify Image', 'btn btn-primary float-end', 1],
    [p.$(VERIFY).text(), p.$(VERIFY).attr('class'), p.$(VERIFY).parent('.card-footer').length]);
  same('the text says which nodes',
    'A node checks its images on a schedule. Verify Image asks each enabled node to check this image again now. '
      + 'Click Refresh to see the result.', p.$('#image-integrity .form-text').text());

  // ------------------------------------------------------------------ the cells
  const texts = function(title) { return [0, 1, 2, 3].map(function(i) { return p.cell(i, title).text(); }); };
  same('Storage Node', ['n1', 'n2 (Replica node)', 'n3 (Replica node) Disabled', 'n4 (Replica node)'], texts('Storage Node'));
  same('Disabled is a badge', 'badge text-bg-secondary', p.cell(2, 'Storage Node').find('.badge').attr('class'));
  same('Storage Group', ['Main Primary', 'Main Primary', 'R&D', 'Main Primary'], texts('Storage Group'));
  same('Primary is a badge', 'badge text-bg-secondary', p.cell(0, 'Storage Group').find('.badge').attr('class'));
  same('State', [['Verified', 'badge text-bg-success'], ['Stale', 'badge text-bg-warning'],
    ['Failed', 'badge text-bg-danger'], ['Not Verified', 'badge text-bg-secondary']], [0, 1, 2, 3].map(function(i) {
    const badge = p.cell(i, 'State').find('.badge');
    return [badge.text(), badge.attr('class')];
  }));
  same('the message, with both lines, and the wait are below the state, as text',
    ['one <b>line</b>\ntwo', 'Waits <i>long</i>'],
    p.cell(1, 'State').find('div.small').toArray().map(function(d) { return d.textContent; }));
  same('Generation', ['100', '9 / 100', '10', '0'], texts('Generation'));
  same('a stale copy says why', 'Checked at generation 9. The image is now at generation 100.',
    p.cell(1, 'Generation').find('span').attr('title'));
  ['Last Attempt', 'Last Success', 'Last Full Read'].forEach(function(title) {
    same(title, ['12/05/2026 8:00 am', '01/02/2027 8:00 am', '11/30/2026 8:00 am', 'Never'], texts(title));
  });
  same('Duration', ['10 seconds', '0 seconds', '9 seconds', ''], texts('Duration'));
  same('Problems', ['None', 'None', '12 problems', '1 problem'], [0, 1, 2, 3].map(function(i) {
    const cell = p.cell(i, 'Problems');
    return cell.find('summary').text() || cell.text();
  }));
  same('the files, as text, and the line for the rest',
    ['Checksum differs d1/<b>p1</b>.img', 'odd<i> d2.img', 'Showing the first 2 of 12.'],
    p.cell(2, 'Problems').find('details li').toArray().map(function(li) { return p.$(li).text(); }));
  same('no value is markup', 0, p.$('#image-integrity-table tbody').find('b, i').length);

  // ------------------------------------------------------ the sort and the search
  const orders = {
    'Generation': ['n4', 'n2', 'n3', 'n1'],
    'Duration': ['n4', 'n2', 'n3', 'n1'],
    'Problems': ['n1', 'n2', 'n4', 'n3'],
    'Last Attempt': ['n4', 'n3', 'n1', 'n2'],
    'Last Success': ['n4', 'n3', 'n1', 'n2'],
    'Last Full Read': ['n4', 'n3', 'n1', 'n2'],
    'State': ['n3', 'n4', 'n2', 'n1']
  };
  for (const title of Object.keys(orders)) {
    p.sort(title);
    await settle();
    same(title + ' sorts by value', orders[title], p.nodes());
  }
  p = await loaded(pages.edit);
  const finds = {
    'a state by its label': ['Not Verified', ['n4']],
    'a date as it shows': ['11/30/2026', ['n3']],
    'a group with a "&"': ['R&D', ['n3']],
    'a disabled node': ['Disabled', ['n3']],
    'a file with a tag': ['<b>p1</b>', ['n3']]
  };
  for (const what of Object.keys(finds)) {
    p.search(finds[what][0]);
    await settle();
    same('the search finds ' + what, finds[what][1], p.nodes());
  }

  // ------------------------------------------------------------- the empty text
  p = await loaded(pages.edit, []);
  same('an answer with no rows: the text, and nothing to verify', [NONE, true], [p.says(), p.isOff()]);
  p.refresh();
  same('it says that it loads again', [LOADING, false], [p.says(), p.isOff()]);
  p.list().reply(500, {error: 'No <b>such</b> thing'});
  await settle();
  same('a failed load says so, and Verify Image is on', [FAIL, false], [p.says(), p.isOff()]);
  same('with the reason of the server', [['image-integrity-table', 'HTTP 500 - No <b>such</b> thing', 'error']], p.toasts);
  p = open(pages.edit);
  await settle();
  p.list().reply(500, {error: 'x'});
  await settle();
  same('the first load can fail too', [FAIL, false], [p.says(), p.isOff()]);
  p.refresh();
  p.list().reply(200, {data: copy(ROWS)});
  await settle();
  same('and Refresh then shows the rows', [4, false], [p.trs().length, p.isOff()]);

  // -------------------------------------------------------------------- Refresh
  p = await loaded(pages.edit);
  p.refresh();
  same('Refresh asks once, and says that it loads', [2, LOADING, false], [p.lists.length, p.says(), p.isOff()]);
  p.list().reply(200, {data: pending()});
  await settle();
  same('and shows the new states', AFTER, p.states());
  p.refresh();
  p.list().reply(500, {error: 'x'});
  await settle();
  same('a Refresh that fails does not say that there is no node', [FAIL, false], [p.says(), p.isOff()]);
  p.refresh();
  p.list().reply(0, null);
  await settle();
  same('the same with no answer', [FAIL, false], [p.says(), p.isOff()]);
  p.refresh();
  p.refresh();
  same('a second click asks again, and still says that it loads', LOADING, p.says());
  p.list().reply(200, {data: copy(ROWS)});
  await settle();
  same('and each row shows once', ['n1', 'n2', 'n3', 'n4'], p.nodes());

  // --------------------------------------------------------------- Verify Image
  p = await loaded(pages.edit);
  p.search('n');
  await settle();
  p.sort('Generation');
  await settle();
  p.table().page.len(3).page(1).draw(false);
  same('before: page 2 of the sorted list', ['n1'], p.nodes());
  p.verify();
  p.verify();
  same('Verify Image posts the image once', [1, 'POST', {imageid: '7'}], [p.posts.length, p.post().type, p.post().data]);
  same('it is off meanwhile, and the rows stay', [true, ['Verified']], [p.isOff(), p.states()]);
  p.post().reply(202, {msg: 'ok', rows: pending()});
  await settle();
  same('its rows replace the table, with the same search, sort and page', [['n1'], ['Pending'], 'n', 1, false, 1],
    [p.nodes(), p.states(), p.table().search(), p.table().page(), p.isOff(), p.lists.length]);
  p.table().page.len(10).draw();
  same('each row is there once, and the disabled node keeps its state', [['n4', 'n2', 'n3', 'n1'], AFTER],
    [p.nodes(), p.states()]);
  p.verify();
  p.post().reply(409, {error: 'no'});
  await settle();
  same('a refusal keeps the rows, shows the reason, and the button works', [4, [409, 'no'], false],
    [p.trs().length, p.toasts[p.toasts.length - 1], p.isOff()]);

  p.verify();
  p.post().reply(202, {msg: 'ok'});
  await settle();
  same('an answer without rows keeps the rows, and the button works', [4, false], [p.trs().length, p.isOff()]);

  // ------------------------------------------------------ a list beside the post
  p = await loaded(pages.edit);
  p.verify();
  p.refresh();
  same('a load does not turn the button on during the post', true, p.isOff());
  p.post().reply(202, {rows: pending()});
  await settle();
  same('the rows of the post show at once', AFTER, p.states());
  p.list().reply(200, {data: copy(ROWS)});
  await settle();
  same('a list that was asked before does not replace them', AFTER, p.states());
  p.refresh();
  p.list().reply(200, {data: copy(ROWS)});
  await settle();
  same('the next Refresh does', ['Verified', 'Stale', 'Failed', 'Not Verified'], p.states());
  p.verify();
  p.refresh();
  p.post().reply(202, {rows: pending()});
  await settle();
  p.list().reply(500, {error: 'x'});
  await settle();
  same('when that list fails, the rows stay too', AFTER, p.states());
  p.verify();
  p.refresh();
  p.list().reply(200, {data: []});
  await settle();
  p.post().reply(409, {error: 'x'});
  await settle();
  same('a list with no rows, and a post that is refused', [NONE, true], [p.says(), p.isOff()]);

  p = open(pages.edit);
  await settle();
  p.verify();
  p.post().reply(202, {rows: pending()});
  await settle();
  p.list().reply(200, {data: copy(ROWS)});
  await settle();
  same('the same during the first load, each row once', AFTER, p.states());

  p = open(pages.edit, {layout: true});
  await settle();
  p.verify();
  p.post().reply(202, {rows: pending()});
  await settle();
  same('a post that ends before the saved layout is here', [0, false], [p.lists.length, p.isOff()]);
  p.layout();
  await settle();
  p.list().reply(200, {data: pending()});
  await settle();
  same('the list then has its rows, each once', AFTER, p.states());

  // ----------------------------------------------------- the tab, and a viewer
  p = await loaded(pages.edit);
  let adjusted = 0;
  p.win.fogAdjustAllTables = function() { adjusted++; };
  p.$('a[href="#image-integrity"]').tab('show');
  await settle();
  same('opening the tab sizes the columns, and asks for no list', [1, 1], [adjusted, p.lists.length]);
  p = await loaded(pages.edit, null, {hash: '#image-integrity'});
  check('the hash opens the tab', p.$('#image-integrity').hasClass('active'));
  p = await loaded(pages.view);
  same('a viewer sees the rows and no button', [4, 0, 0],
    [p.trs().length, p.$(VERIFY).length, p.$('#image-integrity .card-footer').length]);
  same('no error on the page', [], p.errors);

  console.log(failures ? failures + ' failed' : 'all passed');
  process.exit(failures ? 1 : 0);
}()).catch(function(e) {
  console.log('FAIL: ' + (e && e.stack || e));
  process.exit(1);
});
NODEEOF
