#!/bin/bash
#
# The Status cell of Active Tasks says when FOS never reported back (#4487).
#
# This runs the whole fog.task.list.js in jsdom (tests/lib/fog-page.js) with
# the real fog.common.js and DataTables, on the page that _tabbed() draws for a
# user who may start tasks and for one who may only view them. Only the server
# is a stand-in.
#
# Usage: bash tests/task-no-report-hint-js.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u
cd "$(dirname "$0")/.." || exit 1

missing() {
    [ -n "${CI:-}" ] && { echo "FAIL: $1 is not installed"; exit 1; }
    echo "SKIP: $1 is not installed"
    exit 0
}
command -v node >/dev/null 2>&1 || missing node
command -v php >/dev/null 2>&1 || missing php

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT

for who in viewer tasker; do
    php -- "$who" >"$WORK/$who.html" 2>"$WORK/errors" <<'PHPEOF'
<?php
require_once getcwd() . '/tests/lib/fog-test-harness.php';
FogTestHarness::boot('task-no-report-hint-js');
FogTestHarness::fakeDb();
$user = (new \FOG\Items\User())->set('id', 3)->set('name', 'someone');
foreach (['FOGBase', 'Authorization'] as $class) {
    FogTestHarness::setStatic($class, 'FOGUser', $user);
}
FogTestHarness::setStatic('Authorization', '_taskTypes', [1 => 'Deploy']);
FogTestHarness::setStatic('Authorization', '_registry', null);
FogTestHarness::setStatic(
    'Authorization',
    '_permCache',
    [3 => 'viewer' === $argv[1] ? ['task.view'] : ['*']]
);
$GLOBALS['node'] = 'task';
$GLOBALS['sub'] = 'active';
$tabbed = new \ReflectionMethod(\FOG\Pages\TaskManagement::class, '_tabbed');
$tabbed->setAccessible(true);
ob_start();
$tabbed->invoke(
    (new \ReflectionClass(\FOG\Pages\TaskManagement::class))->newInstanceWithoutConstructor(),
    'active'
);
$html = ob_get_clean();
while (ob_get_level()) {
    ob_end_clean();
}
echo $html;
PHPEOF
    grep -q 'id="task-initial-tab"' "$WORK/$who.html" || {
        echo "FAIL: the task page of a $who was not drawn"
        cat "$WORK/errors"
        exit 1
    }
done

node - "$WORK" <<'NODEEOF'
const fs = require('node:fs');
const fog = require('./tests/lib/fog-page.js');
const js = 'packages/web/management/js/';
const pause = (ms) => new Promise((done) => setTimeout(done, ms));
// Without this, node prints the whole minified line of the error.
process.on('uncaughtException', (e) => {
  fog.check('no exception', '', String(e && e.message || e));
  process.exit(1);
});

const DOCS = 'https://docs.fogproject.org/en/latest/kb/troubleshooting/black-screen-after-init-xz';
const TEXT = 'FOG sent the boot files at 2026-12-30 10:05:12 CST. FOS has not reported back.';
const row = (id, noReport) => ({id, hostid: 3, hostname: 'lab' + id, hostLabel: '', tasktypename: 'Deploy',
  imagename: '', storagenodename: '', createdBy: '', taskstatename: 'Queued', taskstateicon: 'bookmark',
  scheduledStartTime: '', checkInTime: '', percent: '', timeRemaining: '', dataCopied: '', bpm: '', isForced: '0', typeID: 1, stateID: 1, noReport});

// The Active Tasks tab. The server answers later, as a real one does.
async function open(who, rows, change) {
  const win = fog.open(fs.readFileSync(process.argv[2] + '/' + who + '.html', 'utf8'),
    {address: '?node=task&sub=active', tables: true});
  const {$} = win;
  const page = {win, $, rows, errors: []};
  win.addEventListener('error', (e) => page.errors.push(e.message));
  ['bootstrap5.bundle.min.js', 'moment.min.js'].forEach((name) => win.eval(fs.readFileSync(js + name, 'utf8')));
  $.fn.dataTable.ext.errMode = 'throw';
  $.fn.tab = function() {
    this[0].dispatchEvent(new win.CustomEvent('shown.bs.tab', {bubbles: true}));
  };
  win.Common.node = 'task';
  $.ajaxTransport('+*', (request) => ({
    send: (headers, complete) => setTimeout(() => {
      const draw = Number(new win.URLSearchParams(request.data).get('draw'));
      const list = {draw, recordsTotal: page.rows.length, recordsFiltered: page.rows.length, data: page.rows};
      complete(200, 'OK', {text: JSON.stringify(draw ? list : {})}, 'Content-Type: application/json');
    }, 1),
    abort: () => {}
  }));
  (change || (() => {}))($);
  win.eval(fs.readFileSync(js + 'fog/task/fog.task.list.js', 'utf8'));
  const sel = '#active-tasks-table';
  for (let i = 0; i < 250 && !$(sel + ' tbody tr#1').length; i++) {
    await pause(20);
  }
  page.cell = (id) => $(sel + ' tbody tr#' + id + ' td.fog-task-status-col');
  page.selected = () => $(sel).DataTable().rows({selected: true}).ids().toArray();
  // A click as a browser makes it. Answers whether the link would open.
  page.click = (el) => {
    const event = new win.MouseEvent('click', {bubbles: true, cancelable: true});
    ['mousedown', 'mouseup'].forEach((name) => el.dispatchEvent(new win.MouseEvent(name, {bubbles: true})));
    el.dispatchEvent(event);
    return !event.defaultPrevented;
  };
  // The next draw, as the poll makes it.
  page.redraw = () => new Promise((done) => {
    $(sel).one('draw.dt', () => setTimeout(done, 1));
    $(sel).DataTable().ajax.reload(null, false);
  });
  return page;
}

(async () => {
  for (const who of ['viewer', 'tasker']) {
    const p = await open(who, [row(1, TEXT), row(2, '')]);
    const has = (name, want, got) => fog.check(who + ': ' + name, want, got);
    has('the page has the force start marker', who === 'tasker', p.$('#force-start-config').length > 0);
    const line = p.cell(1).children('div');
    const link = line.find('a');
    has('the line is below the state', ['Queued', TEXT + ' What can cause this?'],
      [p.cell(1).contents().first().text().trim(), line.text()]);
    has('its classes', 'small text-body-secondary text-wrap', line.attr('class'));
    has('the link', [DOCS, '_blank', 'noopener noreferrer', 'What can cause this?'],
      [link.attr('href'), link.attr('target'), link.attr('rel'), link.text()]);
    has('a task with no hint has the state only', ['Queued', 0],
      [p.cell(2).text().trim(), p.cell(2).children('div').length]);
    has('a click on the link opens the page', true, p.click(link[0]));
    has('and does not select the row', [], p.selected());
    p.click(line[0]);
    has('a click on the text beside it selects the row', ['1'], p.selected());
    has('a click on the link then opens the page', true, p.click(p.cell(1).find('a')[0]));
    has('and keeps the row selected', ['1'], p.selected());

    p.rows = [row(1, ''), row(2, TEXT)];
    await p.redraw();
    has('after the next draw the line is on the other task', [0, 1],
      [p.cell(1).children('div').length, p.cell(2).children('div').length]);
    has('and its link does not select the row either', [true, false],
      [p.click(p.cell(2).find('a')[0]), p.selected().includes('2')]);
    has('no script error', [], p.errors);
  }

  const bad = '<img src=x class="bad">&amp;"';
  const p = await open('viewer', [row(1, bad)], ($) => $('#task-initial-tab').attr('data-no-report-link', bad));
  fog.check('markup in both texts stays text', [0, bad + ' ' + bad],
    [p.cell(1).find('.bad').length, p.cell(1).children('div').text()]);
  fog.finish();
})();
NODEEOF
