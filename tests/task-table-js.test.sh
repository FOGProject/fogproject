#!/bin/bash
#
# The table on the Tasks tab of a host and of a group, in the browser (#4217).
#
# A filter, a sort and a search take the rows out of the page and put them
# back, so a click that was bound to each link once is lost, or runs two times.
#
# This runs the whole fog.host.edit.js and fog.group.edit.js in jsdom
# (tests/lib/fog-page.js) with the real fog.common.js and DataTables, on the
# HTML that hostTasks() and groupTasks() draw. Only the server, the widgets of
# the other tabs and Bootstrap's modal are stand-ins.
#
# Usage: bash tests/task-table-js.test.sh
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

for who in host group; do
    php -- "$who" >"$WORK/$who.html" 2>"$WORK/errors" <<'PHPEOF'
<?php
require_once getcwd() . '/tests/lib/task-table-page.php';
FogTestHarness::boot('task-table-js');
$page = new TaskTablePage();
$page->hooks->on = [strtoupper($argv[1]) . '_ADVANCEDTASKS_DATA' => static function (array &$data) {
    $data['<a href="?node=x&sub=gift" class="taskitem"><i class="fas fa-gift fa-2x"></i><br/> Gift </a>']
        = 'One. <a href="https://fog.example">Two</a>.';
}];
$html = $page->tab($argv[1]);
if ('group' === $argv[1]) {
    // edit() prints the dialog of a group after the tabs.
    $modal = new \ReflectionMethod(\FOG\Pages\GroupManagement::class, '_groupTaskModal');
    $modal->setAccessible(true);
    $html .= $modal->invoke(
        (new \ReflectionClass(\FOG\Pages\GroupManagement::class))->newInstanceWithoutConstructor()
    );
}
while (ob_get_level()) {
    ob_end_clean();
}
echo $html;
PHPEOF
    grep -q 'id="task-modal"' "$WORK/$who.html" || {
        echo "FAIL: the Tasks tab of a $who was not drawn"
        cat "$WORK/errors"
        exit 1
    }
done

node - "$WORK" <<'NODEEOF'
const fs = require('node:fs');
const fog = require('./tests/lib/fog-page.js');
const { check, finish } = fog;
const scripts = 'packages/web/management/js/fog/';
const settle = () => new Promise((done) => setTimeout(done, 30));

// The edit page of a host or a group, with its Tasks tab.
const open = async (who) => {
  const win = fog.open(fs.readFileSync(process.argv[2] + '/' + who + '.html', 'utf8'),
    { address: '?node=' + who + '&sub=edit&id=7', tables: true });
  const $ = win.$;
  const id = '#' + who + '-tasks-table';
  const page = { win, $, requests: [], stored: null, errors: [] };
  win.addEventListener('error', (e) => page.errors.push(e.message));
  $.fn.dataTable.ext.errMode = 'throw';
  win.Pace = { track: (fn) => fn(), ignore: (fn) => fn() };
  win.Common.id = 7;
  win.Common.node = who;
  win.Common.iCheck = () => {};
  $.notifyFromAPI = () => {};
  win.fogPrefStore = (key, value) => { page.stored = JSON.parse(value); };
  win.fogPrefFetch = (key, done) => done(null, '');
  ['select2', 'inputmask', 'slider', 'datetimepicker', 'cron', 'tooltip', 'setLoading', 'modal'].forEach((name) => {
    $.fn[name] = function() { return this; };
  });
  // The tables of the other tabs are not on this page.
  const real = $.fn.registerTable;
  const none = {
    rows: () => ({ ids: () => ({ toArray: () => [] }), data: () => [], count: () => 0, deselect: () => {} }),
    table: () => ({ container: () => win.document.createElement('div'), node: () => win.document.createElement('table') }),
    page: { info: () => ({ recordsDisplay: 0 }) },
    ajax: { params: () => ({}), reload: () => {} },
    on: () => none,
    off: () => none,
    search: () => none,
    draw: () => none,
  };
  $.fn.registerTable = function(onSelect, opts) {
    return this.is(id) ? real.call(this, onSelect, opts) : none;
  };
  // Each request that a click sends. The page's own reads come before it.
  $.ajaxTransport('+*', (opts) => ({
    send: (headers, complete) => {
      page.requests.push([opts.type.toUpperCase(), opts.url, decodeURIComponent(opts.data || '')]);
      complete(200, 'OK', { text: JSON.stringify({ msg: '<form></form>' }) }, 'Content-Type: application/json');
    },
    abort: () => {},
  }));
  win.eval(fs.readFileSync(scripts + who + '/fog.' + who + '.edit.js', 'utf8'));
  await settle();
  page.names = () => $(id + ' tbody .fog-task-type').toArray().map((td) => $(td).text().trim());
  page.pick = (category) => $(id + '-category').val(category).trigger('change');
  page.table = $.fn.dataTable.isDataTable(id) ? $(id).DataTable() : null;
  page.row = (name) => $(id + ' tbody tr').filter((i, tr) => $(tr).find('.fog-task-type').text().trim() === name);
  page.child = (name) => page.row(name).next('tr').not('[data-category]').find('td');
  // The requests of one click on a task.
  page.click = async (name) => {
    page.requests.length = 0;
    const event = new win.MouseEvent('click', { bubbles: true, cancelable: true });
    const link = page.row(name).find('a').get(0);
    if (!link) {
      return 'no link ' + name;
    }
    link.dispatchEvent(event);
    await settle();
    return [event.defaultPrevented].concat(page.requests);
  };
  return page;
};

(async () => {
  const want = {
    host: {
      all: ['Deploy', 'Capture', 'Shut Down', 'Restart', 'Wake-Up', 'Memtest', '<b>x</b>', 'Gift'],
      basic: ['Deploy', 'Capture'],
      power: ['Shut Down', 'Restart', 'Wake-Up'],
      byName: ['<b>x</b>', 'Capture', 'Deploy', 'Gift', 'Memtest', 'Restart', 'Shut Down', 'Wake-Up'],
    },
    group: {
      all: ['Deploy', 'Multi-Cast', 'Wake-Up', 'Memtest', '<b>x</b>', 'Gift'],
      basic: ['Deploy', 'Multi-Cast'],
      power: ['Wake-Up'],
      byName: ['<b>x</b>', 'Deploy', 'Gift', 'Memtest', 'Multi-Cast', 'Wake-Up'],
    },
  };
  for (const who of ['host', 'group']) {
    const page = await open(who);
    const { $, table } = page;
    const has = (name, expected, got) => check(who + ': ' + name, expected, got);
    if (!table) {
      has('the tab has the table', true, false);
      continue;
    }

    // ------------------------------------------------- the table and its tools
    has('every task is there at first, in the order of the server', want[who].all, page.names());
    const buttons = $('.dt-buttons button').toArray().map((b) => $(b).text().trim());
    has('no Refresh and no Select All', [], buttons.filter((b) => /Refresh|Select All/.test(b)));
    has('the category is drawn as text, not as a number', 0, $('td.dt-type-numeric').length);
    has('a search box and a count, and no pages', [1, 1, 0],
      ['.dt-search input', '.dt-info', '.dt-paging button'].map((part) => $(part).length));

    // -------------------------------------------------------------- the filter
    page.pick('basic');
    has('Basic', want[who].basic, page.names());
    page.pick('power');
    has('Power', want[who].power, page.names());
    has('the saved layout does not hold the filter', false, /power/.test(JSON.stringify(page.stored)));
    page.pick('advanced');
    has('Advanced', ['Memtest', '<b>x</b>', 'Gift'], page.names());
    table.search('memory').draw();
    has('the search and the filter work together', ['Memtest'], page.names());
    page.pick('basic');
    has('a search with no match in the category', [], page.names());
    table.search('').draw();
    page.pick('all');
    has('All shows each task again', want[who].all, page.names());
    // A second table on the page is not filtered.
    $('body').append('<table id="other"><thead><tr><th>a</th></tr></thead><tbody><tr><td>1</td></tr></tbody></table>');
    page.pick('power');
    has('the filter is for this table only', 1, $('#other').DataTable().rows({ search: 'applied' }).count());
    page.pick('all');

    // ---------------------------------------------------------------- the sort
    table.order([0, 'asc']).draw();
    has('by name', want[who].byName, page.names());
    table.order([1, 'desc']).draw();
    has('by category: the place, not the letter',
      ['advanced', 'power', 'basic'], [...new Set($('tr[data-category]').toArray().map((tr) => $(tr).data('category')))]);

    // --------------------------------------------------------- the description
    if (who === 'host') {
      table.search('zebra').draw();
      has('the search finds a word of the hidden part', ['Capture'], page.names());
      table.search('onerror').draw();
      has('markup in a description is text for the search too', ['Capture'], page.names());
      const button = page.row('Capture').find('.fog-task-more');
      button.trigger('click');
      has('the button opens the whole text', ['true', 'fas fa-chevron-down',
        'Reads the whole disk of the computer. Then it writes a zebra & <img src=x onerror="window.pwned=1"> to the server.', 0],
      [button.attr('aria-expanded'), button.find('i').attr('class'), page.child('Capture').text(), $('img').length]);
      table.search('').draw();
      table.order([0, 'asc']).draw();
      has('it stays open after a sort', true, page.child('Capture').text().includes('zebra'));
      button.trigger('click');
      has('a second click closes it', ['false', 'fas fa-chevron-right', 0],
        [button.attr('aria-expanded'), button.find('i').attr('class'), page.child('Capture').length]);
    }
    page.row('Gift').find('.fog-task-more').trigger('click');
    has('the whole description of a hook keeps its link', 'https://fog.example', page.child('Gift').find('a').attr('href'));
    has('a short description has no button', 0, page.row('Deploy').find('.fog-task-more').length);

    // -------------------------------------------------------------- the clicks
    has('a click on a task opens its form, once',
      [true, ['GET', '?node=' + who + '&sub=deploy&id=7&type=1', '']], await page.click('Deploy'));
    has('the title of the dialog', 'Deploy', $('.task-name').text());
    has('a task of a hook opens its form, once', [true, ['GET', '?node=x&sub=gift', '']], await page.click('Gift'));
    has('its title has no spaces around it', 'Gift', $('.task-name').text());
    if (who === 'host') {
      for (const [name, action] of [['Shut Down', 'shutdown'], ['Restart', 'reboot']]) {
        has(name + ' posts at once, once, for this host',
          [true, ['POST', '../management/index.php?node=host&sub=taskPowerMulti', 'action=' + action + '&hosts[]=7']],
          await page.click(name));
      }
    }
    has('no script error', [], page.errors);
  }

  // A pending host has no Tasks tab.
  const win = fog.open('', { tables: true });
  const before = win.$.fn.dataTable.ext.search.length;
  win.$.registerTaskTable('#host-tasks-table');
  check('a page without the table adds no filter', before, win.$.fn.dataTable.ext.search.length);
  finish();
})();
NODEEOF
