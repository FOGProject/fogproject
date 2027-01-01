#!/bin/bash
#
# The dialog for a new task that is refused over tasks in the way (#4015).
#
# It runs the real fog.common.js and fog.host.edit.js in jsdom
# (tests/lib/fog-page.js) on the real Bootstrap. Only the server and the form
# widgets are stand-ins.
#
# Usage: bash tests/task-conflict-dialog-js.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u
cd "$(dirname "$0")/.." || exit 1
if ! command -v node >/dev/null 2>&1; then
    [ -n "${CI:-}" ] && { echo "FAIL: node is not installed"; exit 1; }
    echo "SKIP: node is not installed"
    exit 0
fi

node <<'NODEEOF'
const fs = require('fs');
const fog = require('./tests/lib/fog-page.js');
const { check, finish } = fog;
const js = './packages/web/management/js/';
const settle = async (win) => {
  await fog.settle(win);
  await fog.until(() => win.$('.modal-backdrop').length === win.$('.modal.show').length);
};
const body = '<div class="modal fade" id="task-modal" tabindex="-1"><div class="modal-dialog"><div class="modal-content">'
  + '<h4><span class="task-name"></span></h4><div id="task-form-holder"></div>'
  + '<button type="button" id="tasking-send">Create</button>'
  + '<button type="button" id="tasking-close" data-bs-dismiss="modal">Cancel</button></div></div></div>';
const form = JSON.stringify({ msg: '<form id="group-deploy-form" method="post" action="?sub=deploy&post=1">'
  + '<input type="radio" name="scheduleType" value="instant" checked><input type="radio" name="scheduleType" value="single"></form>' });
const conflict = (id, host, name) => ({
  host: { id: host, name },
  existingTask: { id, typeId: 1, typeLabel: 'Deploy', stateId: 1, stateLabel: 'Queued', createdAt: null },
  actions: { view: true, cancel: true, cancelConfirmation: 'rev-' + id, cancelWarning: 'warning-' + id },
});
const labels = {};
['requested', 'view', 'pick', 'pickCancel', 'cancel', 'leaveOut', 'close', 'retry', 'excludeAll', 'replaceAll', 'others',
  'canceled', 'selection'].forEach((key) => { labels[key] = 'L-' + key; });
const refusal = (more) => Object.assign({
  code: 'task.active_conflict', error: 'busy', title: 'Task Conflict', labels,
  requestedTask: { typeId: 1, typeLabel: 'Deploy' }, targetHostIds: [1, 2, 3],
  conflicts: [conflict(10, 1, '<b>lab-1</b>'), conflict(11, 2, 'lab-2')], canExcludeAll: true, canReplaceAll: true,
}, more);

const load = async () => {
  const win = fog.open(body, { address: '?node=group' });
  ['bootstrap5.bundle.min.js', 'fog/bootstrap-jquery-shim.js'].forEach(
    (file) => win.eval(fs.readFileSync(js + file, 'utf8')));
  const { $ } = win;
  const page = { win, $, sent: [], answers: [], asked: [], errors: [], id: (id) => win.document.getElementById(id) };
  win.addEventListener('error', (e) => page.errors.push(e.message));
  win.Pace = { track: (fn) => fn(), ignore: (fn) => fn() };
  win.Common.id = 7;
  win.Common.node = 'group';
  win.Common.iCheck = () => {};
  win.confirm = (text) => { page.asked.push(text); return page.says !== false; };
  $.notify = $.notifyFromAPI = () => {};
  ['select2', 'inputmask', 'slider', 'datetimepicker', 'cron'].forEach((widget) => {
    $.fn[widget] = function() { return this; };
  });
  $.ajaxTransport('+*', (request) => ({
    send: (headers, complete) => {
      const answer = (status, text) => complete(status, status < 300 ? 'OK' : 'Refused', { text }, 'Content-Type: application/json');
      if (request.type.toUpperCase() === 'GET') {
        answer(200, /sub=deploy/.test(request.url) ? form : '{}');
        return;
      }
      const data = typeof request.data === 'string' ? new win.URLSearchParams(request.data) : request.data;
      page.sent.push({ url: request.url, get: (name) => data.get(name) });
      const [status, reply] = page.answers.shift() || [201, { msg: 'ok' }];
      answer(status, JSON.stringify(reply));
    },
    abort: () => {},
  }));
  page.open = async () => { $.openGroupTaskForm('Deploy', '?node=group&sub=deploy&id=7&type=1'); await settle(win); };
  page.click = async (el) => { el.click(); await settle(win); };
  page.isOpen = (id) => !!page.id(id) && page.id(id).classList.contains('show');
  page.rows = () => $('#task-blocked-modal li').toArray();
  page.refused = async (more) => {
    await page.open();
    page.answers.push([409, refusal(more)]);
    await page.click(page.id('tasking-send'));
  };
  return page;
};
const off = (page, id) => page.id(id).disabled;

(async () => {
  let page = await load();
  await page.refused();
  check('the dialog opens over the form', [true, true], [page.isOpen('task-blocked-modal'), page.isOpen('task-modal')]);
  check('a name is text, never markup', [0, true],
    [page.$('#task-blocked-modal li b').length, page.rows()[0].textContent.includes('<b>lab-1</b>')]);
  check('no button in a row', 0, page.$('#task-blocked-modal li button').length);
  check('one red button below the list, on the left', [1, true, true], [page.$('#task-blocked-modal .btn-danger').length,
    page.id('task-blocked-cancel').classList.contains('float-start'),
    !!(page.rows()[1].compareDocumentPosition(page.id('task-blocked-cancel')) & 4)]);
  check('Close is an outline on the left', 'btn btn-outline-secondary float-start', page.id('task-blocked-close').className);
  check('one primary, the last of the footer', ['task-blocked-exclude-all', 1],
    [page.$('#task-blocked-modal .modal-footer button').last().attr('id'), page.$('#task-blocked-modal .btn-primary').length]);
  check('nothing to cancel before a row is selected', [true, true], [off(page, 'task-blocked-cancel'), off(page, 'task-blocked-leave-out')]);
  check('no sentence about other tasks', null, page.id('task-blocked-others'));
  check('the form button says retry', 'L-retry', page.id('tasking-send').textContent);

  await page.click(page.rows()[0]);
  check('a click selects a row', ['true', false], [page.rows()[0].getAttribute('aria-selected'), off(page, 'task-blocked-cancel')]);
  page.says = false;
  await page.click(page.id('task-blocked-cancel'));
  check('no request when the operator says no', 1, page.sent.length);
  page.says = true;
  page.answers.push([202, { msg: 'ok' }]);
  await page.click(page.id('task-blocked-cancel'));
  check('the cancel asks with the warning of the task', true, page.asked[1].includes('warning-10'));
  check('and names one task and its revision', ['10', 'rev-10', '1'],
    ['tasks[]', 'cancelConfirmation', 'cancelconfirm'].map((name) => page.sent[1].get(name)));
  check('the dialog stays open for the other task', [true, 1], [page.isOpen('task-blocked-modal'), page.rows().length]);
  page.rows()[0].dispatchEvent(new page.win.KeyboardEvent('keydown', { key: ' ', bubbles: true }));
  await settle(page.win);
  check('a key selects a row too', false, off(page, 'task-blocked-cancel'));
  page.answers.push([202, { msg: 'ok' }]);
  await page.click(page.id('task-blocked-cancel'));
  check('it closes after the last one, and the form stays', [false, true], [page.isOpen('task-blocked-modal'), page.isOpen('task-modal')]);
  check('nothing was created by itself', 3, page.sent.length);
  await page.click(page.id('tasking-send'));
  check('the form creates it, with the reviewed hosts', ['[1,2,3]', null, false],
    [page.sent[3].get('targetHostIds'), page.sent[3].get('conflicts'), page.isOpen('task-modal')]);
  check('a closed form gives the button its text back', 'Create', page.id('tasking-send').textContent);
  check('no script error', [], page.errors);

  page = await load();
  await page.refused();
  await page.click(page.rows()[0]);
  await page.click(page.rows()[1]);
  page.answers.push([202, { msg: 'ok' }], [409, { code: 'task.confirmation_changed', error: 'changed', title: 'Task Cancel Fail' }]);
  await page.click(page.id('task-blocked-cancel'));
  check('two tasks are two requests, and a changed one closes the list', [3, false], [page.sent.length, page.isOpen('task-blocked-modal')]);
  await page.click(page.id('tasking-close'));
  check('Cancel gives the button its text back', 'Create', page.id('tasking-send').textContent);
  await page.open();
  check('and the next form has it', 'Create', page.id('tasking-send').textContent);

  page = await load();
  await page.refused();
  await page.click(page.rows()[0]);
  await page.click(page.id('task-blocked-leave-out'));
  check('leaving a host out sends nothing', [1, false], [page.sent.length, page.isOpen('task-blocked-modal')]);
  page.$('input[name="scheduleType"][value="single"]').prop('checked', true).trigger('change');
  check('another schedule drops the choice of hosts', 0, page.$('input[name="targetHostIds"]').length);

  for (const [button, choice] of [['task-blocked-exclude-all', 'exclude'], ['task-blocked-replace-all', 'replace']]) {
    page = await load();
    await page.refused();
    await page.click(page.id(button));
    check(choice + ': the form is posted again with the choice', [2, choice, false, false],
      [page.sent.length, page.sent[1].get('conflicts'), page.isOpen('task-blocked-modal'), page.isOpen('task-modal')]);
  }

  page = await load();
  await page.refused({ otherConflicts: true, canReplaceAll: false });
  check('hidden tasks get one sentence', 'L-others', (page.id('task-blocked-others') || {}).textContent);
  check('no replace without the right', null, page.id('task-blocked-replace-all'));
  page = await load();
  await page.refused({ conflicts: undefined, targetHostIds: undefined, requestedTask: undefined });
  check('hidden tasks alone still leave the choice', [true, 'L-others', 0],
    [page.isOpen('task-blocked-modal'), (page.id('task-blocked-others') || {}).textContent, page.rows().length]);
  check('no script error at the end', [], page.errors);
  finish();
})().catch((e) => { console.log('FAIL: ' + e.stack.slice(0, 2000)); process.exit(1); });
NODEEOF
