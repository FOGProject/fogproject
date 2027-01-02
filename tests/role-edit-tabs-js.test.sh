#!/bin/bash
#
# The Permissions and Task Types tabs of a role, in the browser's half.
#
#   - None, View only, Maintainer and All only tick boxes. Update posts them.
#   - The page counts the boxes that are not saved, against the saved state.
#   - Administrator ticks all boxes, and gives them back when it goes off.
#   - A save of the task types always posts the whole list, also for the rows
#     that a search hides. It asks before it takes the last type away.
#   - A refused save leaves the page as the role is.
#
# This EXECUTES fog.role.edit.js, fog.common.js and the conditional fields on
# the HTML that role-permission-page.test.php draws with the real page class,
# with the real jQuery and DataTables in jsdom. Only the server, the other tabs
# and the question dialog are stubbed. The checks read the posted body.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node, jsdom or php missing the test FAILS if CI is set,
# and prints SKIP otherwise.
#
# Usage: bash tests/role-edit-tabs-js.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u

ROOT="$(cd "$(dirname "$0")/.." && pwd)"

for tool in node php; do
    if ! command -v "$tool" >/dev/null 2>&1; then
        if [ -n "${CI:-}" ]; then
            echo "FAIL: $tool is not installed"
            exit 1
        fi
        echo "SKIP: $tool is not installed"
        exit 0
    fi
done

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT
if ! php "$ROOT/tests/role-permission-page.test.php" html >"$WORK/pages.json" 2>"$WORK/err"; then
    echo "FAIL: the page could not be drawn"
    cat "$WORK/err"
    exit 1
fi

node - "$ROOT" "$WORK/pages.json" <<'NODEEOF'
'use strict';
const fs = require('fs');
const root = process.argv[2];
const {open, check, finish} = require(root + '/tests/lib/fog-page.js');
const pages = JSON.parse(fs.readFileSync(process.argv[3], 'utf8'));
const js = root + '/packages/web/management/js/fog/';
const HINT = 'Turn off All task types and click Update first.';
const ASK = 'This role can then start no task. Hosts, groups and images show no task to its users.';
const NONE = 'This role can start no task.';

/** Opens the two tabs of one role, with a server that records each post. */
async function role(name) {
  const w = open(pages[name], {address: '?node=role&sub=edit&id=7', tables: true});
  const $ = w.jQuery;
  const p = {w, $, posts: [], asked: [], reloads: 0, answer: [200, {msg: 'Saved', title: 'ok'}], yes: true};
  $.ajaxTransport('+*', opts => ({
    send: (headers, complete) => {
      let answer = [200, {}];
      if (!/userpref/.test(opts.url)) {
        const body = {};
        opts.data.forEach((v, k) => {
          if (k !== 'fog_base') {
            (body[k] = body[k] || []).push(v);
          }
        });
        p.posts.push({url: opts.url, body});
        answer = p.answer;
      }
      w.setTimeout(() => complete(answer[0], 'x', {text: JSON.stringify(answer[1])},
        'Content-Type: application/json'), 1);
    },
    abort: () => {}
  }));
  w.Pace = {track: fn => fn(), ignore: fn => fn()};
  w.bootbox = {confirm: (text, cb) => { p.asked.push(text); cb(p.yes); }};
  $.notify = () => {};
  $.reloadKeepingToasts = () => { p.reloads++; };
  const other = {search: () => other, draw: () => other};
  $.registerGeneralTab = $.registerSiteGrantTab = () => {};
  $.registerAssociationTab = () => other;
  w.eval(fs.readFileSync(js + 'fog.conditional.fields.js', 'utf8'));
  w.eval(fs.readFileSync(js + 'role/fog.role.edit.js', 'utf8'));
  p.settle = () => new Promise(done => w.setTimeout(done, 60));
  p.el = id => w.document.getElementById(id);
  p.click = async id => { p.el(id).click(); await p.settle(); };
  p.ticked = () => $('.role-perm-box:checked').map((i, b) => b.value).get();
  p.total = $('.role-perm-box').length;
  p.unsaved = () => $('#role-perm-unsaved').hasClass('d-none') ? '' : $('#role-perm-unsaved').text();
  p.notask = () => !$('#role-perm-notask').hasClass('d-none');
  p.table = () => $('#role-tasktype-table').DataTable();
  p.select = async ids => {
    p.table().rows().deselect();
    p.table().rows(ids.map(id => '#' + id)).select();
    await p.settle();
  };
  p.selected = () => p.table().rows({selected: true}).ids().toArray();
  p.allowed = () => p.table().rows().data().toArray().filter(r => r.allowed === 'Yes').map(r => Number(r.id));
  p.state = () => $('#role-tasktype-state').text();
  p.inputs = () => $('#role-tasktype-list input').map((i, e) => e.value).get();
  p.last = () => p.posts[p.posts.length - 1];
  p.off = id => p.el(id).disabled;
  await p.settle();
  return p;
}

(async () => {
  // ---- Permissions: the four buttons.
  let p = await role('some');
  const before = ['host.view', 'host.edit', 'image.delete'];
  check('the page opens with the held boxes', before.slice().sort(), p.ticked().sort());
  check('and with no number', '', p.unsaved());
  check('no Task box: no sentence about task types', false, p.notask());

  await p.click('role-perm-fill-all');
  check('All ticks each box', p.total, p.ticked().length);
  check('the number counts against the saved role', 'Boxes changed, not saved yet: ' + (p.total - 3), p.unsaved());
  await p.click('role-perm-fill-view');
  const views = p.ticked();
  check('View only replaces the ticks with the View column', [],
    views.filter(v => !/^[a-z]+\.view$/.test(v)));
  check('View only includes a plugin area', true, views.indexOf('madeup.view') !== -1);
  await p.click('role-perm-fill-maintainer');
  const maintainer = p.ticked();
  check('Maintainer replaces them again', [39, true, false, false, false],
    [maintainer.length].concat(['host.task', 'image.delete', 'madeup.view', 'user.view']
      .map(v => maintainer.indexOf(v) !== -1)));
  await p.click('role-perm-fill-none');
  check('None unticks each box', [[], 'Boxes changed, not saved yet: 3'], [p.ticked(), p.unsaved()]);
  check('no button posts anything', 0, p.posts.length);

  // One box by hand, and back.
  await p.click('role-perm-fill-maintainer');
  await p.click('perm-image-create');
  check('a click on a box changes the number too', 'Boxes changed, not saved yet: 37', p.unsaved());

  // A refusal, then a good save.
  const ticks = p.ticked();
  p.answer = [400, {error: 'You do not hold this.', title: 'no'}];
  await p.click('permission-send');
  check('Update posts the ticked boxes and the names that have no box',
    [1, true, {'permission[]': ticks, 'nobox[]': ['location.view']}], [p.posts.length, /sub=edit/.test(p.last().url), p.last().body]);
  check('a refusal keeps the ticks and the number', [ticks, 'Boxes changed, not saved yet: 37'], [p.ticked(), p.unsaved()]);
  p.answer = [200, {msg: 'Saved', title: 'ok'}];
  await p.click('permission-send');
  check('a good save makes it the saved state', ['', ticks, 0], [p.unsaved(), p.ticked(), p.reloads]);
  await p.click('perm-image-create');
  check('the next change counts from there', 'Boxes changed, not saved yet: 1', p.unsaved());

  // ---- Administrator.
  p = await role('some');
  await p.click('perm-image-delete');
  const own = p.ticked();
  await p.click('role-perm-all');
  check('Administrator ticks and disables each box, and the four buttons',
    [p.total, p.total, 4],
    [p.ticked().length, p.$('.role-perm-box:disabled').length, p.$('[data-perm-fill]:disabled').length]);
  check('the sentence about unknown permissions hides: they do not stay', true, p.$('#role-perm-nobox').hasClass('d-none'));
  await p.click('role-perm-fill-none');
  check('a button does nothing then', p.total, p.ticked().length);
  await p.click('role-perm-all');
  check('off again: the boxes are as they were', [own, 'Boxes changed, not saved yet: 1', 0],
    [p.ticked(), p.unsaved(), p.$('.role-perm-box:disabled').length]);
  check('and nothing was posted', 0, p.posts.length);
  await p.click('role-perm-all');
  await p.click('permission-send');
  check('Administrator posts no box', {allperm: ['1'], 'nobox[]': ['location.view']}, p.last().body);
  check('and the page loads again, because the task types changed too', 1, p.reloads);

  p = await role('full');
  check('a role with full access opens with each box ticked, and no number', [p.total, ''], [p.ticked().length, p.unsaved()]);
  await p.click('role-perm-all');
  check('Administrator off leaves them ticked', [p.total, 0], [p.ticked().length, p.$('.role-perm-box:disabled').length]);
  check('and says that the role has no task type', true, p.notask());
  check('full access: no buttons and no ticks for the task types',
    [null, null, false], [p.el('tasktype-allow'), p.el('tasktype-deny'), p.table().select.style() === 'multi+shift']);

  // ---- The sentence about task types.
  p = await role('none');
  await p.click('perm-host-view');
  check('View needs no task type', false, p.notask());
  await p.click('perm-host-task');
  check('a Task box needs one', true, p.notask());
  await p.select([1]);
  await p.click('tasktype-allow');
  check('after one is allowed the sentence goes', false, p.notask());

  // ---- The task types cannot be read (#4504).
  p = await role('unread');
  check('the box All task types is off, and there is no Update', [true, null], [p.off('role-tasktype-all'), p.el('tasktype-send')]);
  await p.click('perm-host-task');
  check('a role with all task types still counts as one that has them', false, p.notask());

  // ---- Task Types: Allow selected, while a search hides the allowed rows.
  p = await role('some');
  check('the page shows two allowed types', [[1, 3], 'Allowed task types: 2 of 4'], [p.allowed(), p.state()]);
  check('with no row selected the two buttons are off',
    [true, true, 'Select one or more rows first'],
    [p.off('tasktype-allow'), p.off('tasktype-deny'), p.el('tasktype-allow').title]);
  p.table().search('Capture').draw();
  await p.settle();
  check('the search hides the allowed rows', 1, p.$('#role-tasktype-table tbody tr').length);
  p.table().search('a').draw();
  await p.select([2, 14]);
  check('with a row selected they are on', [false, false], [p.off('tasktype-allow'), p.off('tasktype-deny')]);
  await p.click('tasktype-allow');
  check('Allow selected posts the hidden grants too',
    [1, ['tasktype.1', 'tasktype.14', 'tasktype.2', 'tasktype.3'], undefined, true],
    [p.posts.length, (p.last().body['tasktype[]'] || []).sort(), p.last().body.tasktypeall, /role-tasktype/.test(p.last().url)]);
  check('and never all types, also when each type is allowed', ['tasktype[]'], Object.keys(p.last().body));
  check('the cells and the sentence change, and no row is selected',
    [[1, 2, 3, 14], 'Allowed task types: 4 of 4', []], [p.allowed().sort((a, b) => a - b), p.state(), p.selected()]);

  // ---- Do not allow selected, from the menu.
  p.table().search('').draw();
  await p.select([2, 3]);
  await p.click('tasktype-deny');
  check('Do not allow selected posts the rest', ['tasktype.1', 'tasktype.14'], p.last().body['tasktype[]'].sort());
  check('and shows it', [[1, 14], 'Allowed task types: 2 of 4'], [p.allowed(), p.state()]);

  // ---- A refusal.
  await p.select([2]);
  p.answer = [400, {error: 'no', title: 'no'}];
  const list = p.inputs();
  await p.click('tasktype-allow');
  check('a refused save was sent', 3, p.posts.length);
  check('and leaves the inputs, the cells and the selection',
    [list, [1, 14], 'Allowed task types: 2 of 4', ['2'], false],
    [p.inputs(), p.allowed(), p.state(), p.selected(), p.off('tasktype-allow')]);
  p.answer = [200, {msg: 'Saved', title: 'ok'}];

  // ---- The last type.
  await p.select([1, 14]);
  p.yes = false;
  await p.click('tasktype-deny');
  check('taking the last type away asks first', [[ASK], 3], [p.asked, p.posts.length]);
  check('No leaves the page as it was', [list, [1, 14], ['1', '14']], [p.inputs(), p.allowed(), p.selected()]);
  p.yes = true;
  await p.click('tasktype-deny');
  check('Yes posts an empty list', [4, {}], [p.posts.length, p.last().body]);
  check('and the page says so', [[], NONE], [p.allowed(), p.state()]);
  await p.click('tasktype-send');
  check('a role with no type is not asked again', [2, 5], [p.asked.length, p.posts.length]);

  // ---- All task types.
  p = await role('some');
  await p.select([2]);
  await p.click('role-tasktype-all');
  check('All task types turns the two buttons off, and says why',
    [true, true, HINT], [p.off('tasktype-allow'), p.off('tasktype-deny'), p.el('tasktype-allow').title]);
  await p.click('role-tasktype-all');
  check('off again without Update: they are on, and the list is the saved one',
    [false, ['tasktype.1', 'tasktype.3'], 0], [p.off('tasktype-allow'), p.inputs(), p.posts.length]);
  await p.click('role-tasktype-all');
  await p.click('tasktype-send');
  check('All task types posts itself alone', {tasktypeall: ['1']}, p.last().body);
  check('and each type is allowed', [[1, 2, 3, 14], 'This role can start every task type.'], [p.allowed(), p.state()]);
  await p.click('role-tasktype-all');
  await p.select([2]);
  check('off, but not saved: the two buttons stay off', [true, HINT], [p.off('tasktype-allow'), p.el('tasktype-allow').title]);
  await p.click('tasktype-send');
  check('Update keeps each type of today, by name', {'tasktype[]': ['tasktype.1', 'tasktype.2', 'tasktype.3', 'tasktype.14']}, p.last().body);
  check('and asks nothing', 0, p.asked.length);
  await p.select([2]);
  check('now the two buttons work', false, p.off('tasktype-allow'));

  p = await role('alltypes');
  await p.select([1]);
  check('a role opened with all types: the two buttons are off', [true, HINT], [p.off('tasktype-allow'), p.el('tasktype-allow').title]);
  p.answer = [400, {error: 'no', title: 'no'}];
  await p.click('role-tasktype-all');
  await p.click('tasktype-send');
  check('a refused Update leaves what is saved',
    [[1, 2, 3, 14], 'This role can start every task type.', true], [p.allowed(), p.state(), p.off('tasktype-allow')]);

  // ---- A grant for a type that is gone, and a user who may not edit.
  p = await role('gone');
  check('a type that is gone does not count', 'Allowed task types: 1 of 4', p.state());
  await p.select([1]);
  await p.click('tasktype-deny');
  check('so the last type on this server asks', 1, p.asked.length);
  check('and the gone one is dropped, as the server does', [[], []], [p.allowed(), p.inputs()]);

  p = await role('viewer');
  p.table().rows('#1').nodes().to$().find('td').first().trigger('click');
  check('a user who may not edit the role has no buttons and no ticks', [null, []], [p.el('tasktype-allow'), p.selected()]);
  finish();
})().catch(e => {
  console.log('FAIL: ' + (e && e.stack || e));
  process.exit(1);
});
NODEEOF
