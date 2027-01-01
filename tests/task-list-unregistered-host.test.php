<?php
/**
 * A task for an unregistered host shows its MAC, and never its token hash.
 *
 * Forum 18086: a deploy to an unregistered host is a task with no host row
 * (taskHostID NULL). Its grids have no host name to print and no host to link
 * to, so the row carries the MAC the machine booted with. Two halves:
 *
 *   the grids  the render functions of fog.task.list.js print
 *              "<MAC> (unregistered)" with no link, and still link a
 *              registered host. Lifted out of the file and run under node,
 *              so this checks what they DO. Skips without node.
 *   the JSON   TaskManagement::_taskJoinColumns() has no column for the
 *              task's token hash. The hash is credential-equivalent, and the
 *              grid builds its JSON from this list.
 *   the log    the log pane selects logMAC and emits it as `mac`.
 *   the group  a list grouped by Host has the heading "Unregistered hosts"
 *              over these rows (#4384). The whole script runs in jsdom
 *              (tests/lib/fog-page.js) on the page that _tabbed() draws.
 *
 * Usage: php tests/task-list-unregistered-host.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('task-list-unregistered-host');
FogTestHarness::fakeDb();

$t = new FogChecks();
$web = dirname(__DIR__) . '/packages/web';

// --------------------------------------------------------------- the JSON

$cols = new \ReflectionMethod('FOG\Pages\TaskManagement', '_taskJoinColumns');
$cols->setAccessible(true);
$page = (new \ReflectionClass('FOG\Pages\TaskManagement'))
    ->newInstanceWithoutConstructor();
$list = $cols->invoke($page);
$db = array_column($list, 'db');
$dt = array_column($list, 'dt');
$t->check(
    'the task grid columns never include the token hash',
    !in_array('taskTokenHash', $db, true) && !in_array('tokenHash', $dt, true)
);
$t->check(
    'the task grid columns never include the read token hash',
    !in_array('taskReadTokenHash', $db, true) && !in_array('readTokenHash', $dt, true)
);
$t->check(
    'the task grid columns never include the report token hash',
    !in_array('taskReportTokenHash', $db, true) && !in_array('reportTokenHash', $dt, true)
);
$t->check(
    'but the task MAC is there, as `mac`',
    in_array('taskMAC', $db, true) && in_array('mac', $dt, true)
);

// The label is built on the server, translated, and only without a host.
$label = new \ReflectionMethod('FOG\Pages\TaskManagement', '_unregisteredLabel');
$label->setAccessible(true);
$t->check(
    'the server label is "<MAC> (unregistered)" for a row with no host',
    'aa:bb (unregistered)' === $label->invoke(null, null, 'aa:bb')
);
$t->check(
    'and empty for a row with a host, or with no MAC',
    '' === $label->invoke(null, 3, 'aa:bb') && '' === $label->invoke(null, null, '')
);
$byDt = array_column($list, null, 'dt');
$t->check(
    'the task grids carry a hostLabel column built by that formatter',
    isset($byDt['hostLabel']['formatter'])
        && 'x (unregistered)' === $byDt['hostLabel']['formatter']('x', ['hostID' => null])
        && '' === $byDt['hostLabel']['formatter']('x', ['hostID' => 5])
);

// ----------------------------------------------------------- the log pane

$src = file_get_contents($web . '/src/Pages/TaskManagement.php');
$from = new \ReflectionMethod('FOG\Pages\TaskManagement', '_logQueryFrom');
$from->setAccessible(true);
$t->check(
    'the log pane selects the MAC the log row was written with',
    false !== strpos((string)$from->invoke(null), '`taskLog`.`logMAC` AS `logMAC`')
);
$t->check(
    'and emits it as `mac`',
    false !== strpos($src, "['db' => 'logMAC', 'dt' => 'mac']")
);
$t->check(
    'and emits the translated label as `hostLabel`',
    1 === preg_match("/'db' => 'logMAC',\s*'dt' => 'hostLabel'/", $src)
);

// ------------------------------------------------------------- the grids

if (!trim((string)shell_exec('command -v node'))) {
    echo "SKIP  node is not installed; JS render half not executed\n";
    $t->finish();
}
$script = <<<'JS'
const fs = require('fs');
const web = process.argv[2];
const common = fs.readFileSync(web + '/management/js/fog/fog.common.js', 'utf8');
const tasks = fs.readFileSync(web + '/management/js/fog/task/fog.task.list.js', 'utf8');
const esc = common.match(/\$\.escapeHtml = (function\(str\) \{[\s\S]*?\n\})/);
const $ = {};
$.escapeHtml = new Function('return (' + esc[1] + ');')();
// The render function whose body holds `anchor`, cut out by brace matching.
function lift(anchor, nth) {
  let at = -1;
  for (let i = 0; i <= nth; i++) {
    at = tasks.indexOf(anchor, at + 1);
  }
  const start = tasks.lastIndexOf('render: function', at);
  const open = tasks.indexOf('{', start);
  let depth = 0, i = open;
  for (; i < tasks.length; i++) {
    if (tasks[i] === '{') depth++;
    if (tasks[i] === '}' && --depth === 0) break;
  }
  return new Function('$', 'return (' + tasks.slice(start + 8, i + 1) + ');')($);
}
// The server sends the translated text; the JS must not build English.
const unreg = {hostid: null, mac: 'aa:bb:cc:dd:ee:ff', hostname: null,
  hostLabel: 'LABEL aa:bb:cc:dd:ee:ff'};
const reg = {hostid: 3, mac: '', hostname: 'lab', hostLabel: ''};
const out = {};
// Each host column's render function is found by the host link it builds.
const link = 'node=host&sub=edit&id=\' + row.hostid';
const panes = ['active', 'recent', 'logs'];
panes.forEach((name, n) => {
  const fn = lift(link, n);
  out[name] = [fn(null, 'display', unreg), fn('lab', 'display', reg)];
});
out.mac_escaped = lift(link, 0)(null, 'display',
  {hostid: null, hostLabel: '<b>x</b> (unregistered)'});
// The log detail modal: lifted by name and run against a capturing stub.
const at = tasks.indexOf('function showLogDetail(row)');
let depth = 0, end = tasks.indexOf('{', at);
for (let i = end; i < tasks.length; i++) {
  if (tasks[i] === '{') depth++;
  if (tasks[i] === '}' && --depth === 0) { end = i; break; }
}
let html = '';
const stub = function() {
  return {html: function(h) { html = h; }, modal: function() {}};
};
stub.escapeHtml = $.escapeHtml;
stub.each = function(a, f) { a.forEach((v, i) => f(i, v)); };
new Function('$', tasks.slice(at, end + 1) + '; return showLogDetail;')(stub)(
  {hostid: null, hostname: null, mac: 'aa:bb', hostLabel: '<i>x</i> (unregistered)'});
out.modal = html;
console.log(JSON.stringify(out));
JS;
$tmp = tempnam(sys_get_temp_dir(), 'tlu');
file_put_contents($tmp, $script);
$run = shell_exec(
    'node ' . escapeshellarg($tmp) . ' ' . escapeshellarg($web) . ' 2>&1'
);
unlink($tmp);
$got = json_decode((string)$run, true);
if (!is_array($got)) {
    $t->check('the render functions could be lifted: ' . trim((string)$run), false);
    $t->finish();
}
foreach (['active', 'recent', 'logs'] as $pane) {
    $t->check(
        "$pane: an unregistered host prints its MAC, with no link",
        'LABEL aa:bb:cc:dd:ee:ff' === ($got[$pane][0] ?? null)
    );
    $t->check(
        "$pane: a registered host still links by id",
        false !== strpos((string)($got[$pane][1] ?? ''), 'id=3')
            && false !== strpos((string)($got[$pane][1] ?? ''), '>lab</a>')
    );
}
$t->check(
    'the label is HTML-escaped in the grid',
    false === strpos((string)($got['mac_escaped'] ?? ''), '<b>')
        && false !== strpos((string)($got['mac_escaped'] ?? ''), '&lt;b&gt;')
);
$t->check(
    'the log detail modal shows the label, escaped',
    false !== strpos((string)($got['modal'] ?? ''), '&lt;i&gt;x&lt;/i&gt;')
        && false === strpos((string)($got['modal'] ?? ''), '<i>x')
);
$t->check(
    'the JS carries no English "(unregistered)" of its own',
    false === strpos(
        (string)file_get_contents(
            $web . '/management/js/fog/task/fog.task.list.js'
        ),
        "' (unregistered)'"
    )
);

// ------------------------------------------------- the heading of the group

$user = (new \FOG\Items\User())->set('id', 3)->set('name', 'viewer');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_taskTypes', [1 => 'Deploy']);
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic('Authorization', '_permCache', [3 => ['task.view']]);
$GLOBALS['node'] = 'task';
$GLOBALS['sub'] = 'active';
$tabbed = new \ReflectionMethod('FOG\Pages\TaskManagement', '_tabbed');
$tabbed->setAccessible(true);
$pages = [];
foreach (['active', 'recent', 'logs'] as $pane) {
    ob_start();
    $tabbed->invoke($page, $pane);
    $pages[$pane] = ob_get_clean();
}
$script = <<<'JS'
const fs = require('fs');
const [root, file] = process.argv.slice(2);
const fog = require(root + '/tests/lib/fog-page.js');
const js = root + '/packages/web/management/js/';
const pages = JSON.parse(fs.readFileSync(file, 'utf8'));
const tables = {active: 'active-tasks-table', recent: 'recent-tasks-table', logs: 'task-logs-table'};
const row = (id, more) => ({id, hostid: null, hostname: null, hostLabel: '', tasktypename: 'Deploy',
  imagename: '', storagenodename: '', createdBy: '', taskstatename: 'Queued', scheduledStartTime: '',
  checkInTime: '', percent: '', timeRemaining: '', dataCopied: '', bpm: '', statechanged: '', logtime: '', logtype: '', logtext: '', ...more});
const machine = (id, mac) => row(id, {hostLabel: mac + ' (unregistered)'});
const machines = [machine(1, 'aa:aa'), machine(2, 'bb:bb')];
const lab = row(3, {hostid: 3, hostname: 'lab'});
const pause = () => new Promise((done) => setTimeout(done, 20));
// Without this, node prints the whole minified line of the error.
process.on('uncaughtException', (e) => {
  fog.check('no exception', '', String(e && e.message || e));
  process.exit(1);
});

// One pane of the task page, grouped by a column. Only the server is a
// stand-in, and it answers later, as a real one does.
async function open(pane, key, rows, change) {
  const win = fog.open(pages[pane], {address: '?node=task&sub=active', tables: true});
  const {$} = win;
  const sel = '#' + tables[pane];
  const errors = [];
  win.addEventListener('error', (e) => errors.push(e.message));
  ['bootstrap5.bundle.min.js', 'moment.min.js'].forEach((name) => win.eval(fs.readFileSync(js + name, 'utf8')));
  $('<script type="application/json" id="fog-table-groups">').text(
    JSON.stringify({[win.fogGroupPrefKey(tables[pane])]: key})).appendTo('body');
  $.fn.dataTable.ext.errMode = 'throw';
  $.fn.tab = function() {
    this[0].dispatchEvent(new win.CustomEvent('shown.bs.tab', {bubbles: true}));
  };
  win.Common.node = 'task';
  $.ajaxTransport('+*', (request) => ({
    send: (headers, complete) => setTimeout(() => {
      const draw = Number(new win.URLSearchParams(request.data).get('draw'));
      const list = {draw, recordsTotal: rows.length, recordsFiltered: rows.length, data: rows};
      complete(200, 'OK', {text: JSON.stringify(draw ? list : {})}, 'Content-Type: application/json');
    }, 1),
    abort: () => {}
  }));
  (change || (() => {}))($);
  win.eval(fs.readFileSync(js + 'fog/task/fog.task.list.js', 'utf8'));
  for (let i = 0; i < 250 && !$(sel + ' tr.dtrg-start').length; i++) {
    await pause();
  }
  return {
    $, errors,
    headings: () => $(sel + ' tr.dtrg-start').toArray().map((tr) => $(tr).text().trim()),
    text: () => $(sel + ' tbody').text(),
    // The next draw, as the poll makes it.
    redraw: () => new Promise((done) => {
      $(sel).one('draw.dt', () => setTimeout(done, 1));
      $(sel).DataTable().ajax.reload(null, false);
    })
  };
}

(async () => {
  for (const pane of Object.keys(tables)) {
    const p = await open(pane, 'hostname', [...machines, lab]);
    const want = ['Unregistered hosts', 'lab'];
    fog.check(pane + ': grouped by Host, the machines have a heading', want, p.headings());
    fog.check(pane + ': each row still shows its MAC', [true, true],
      ['aa:aa (unregistered)', 'bb:bb (unregistered)'].map((text) => p.text().includes(text)));
    await p.redraw();
    fog.check(pane + ': also after the next draw', want, p.headings());
    fog.check(pane + ': no script error', [], p.errors);
  }
  let p = await open('active', 'hostname', [...machines, row(4), lab]);
  fog.check('a group with another row with no name stays "(empty)"', ['(empty)', 'lab'], p.headings());
  p = await open('active', 'tasktypename', machines);
  fog.check('grouped by another column, the heading stays', ['Deploy'], p.headings());
  p = await open('active', 'hostname', machines, ($) => $('#task-initial-tab').attr('data-unregistered-heading', '<i>x</i>'));
  fog.check('the heading is text, not markup', ['<i>x</i>'], p.headings());
  fog.finish();
})();
JS;
$tmp = tempnam(sys_get_temp_dir(), 'tlu');
$html = tempnam(sys_get_temp_dir(), 'tlu');
file_put_contents($tmp, $script);
file_put_contents($html, json_encode($pages));
exec(
    'node ' . escapeshellarg($tmp) . ' ' . escapeshellarg(dirname(__DIR__))
    . ' ' . escapeshellarg($html) . ' 2>&1',
    $lines,
    $status
);
unlink($tmp);
unlink($html);
foreach ($lines as $line) {
    if (0 === strpos($line, 'ok: ') || 0 === strpos($line, 'FAIL: ')) {
        $t->check($line, 'o' === $line[0]);
    } else {
        echo $line . "\n";
    }
}
$t->check('the script ran to its end', 0 === $status);

$t->finish();
