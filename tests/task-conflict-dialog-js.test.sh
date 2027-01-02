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
  await fog.ready(win);
  await fog.until(() => win.$('.modal-backdrop').length === win.$('.modal.show').length);
};
const body = '<div class="modal fade" id="task-modal" tabindex="-1"><div class="modal-dialog"><div class="modal-content">'
  + '<h4><span class="task-name"></span></h4><div id="task-form-holder"></div>'
  + '<button type="button" id="tasking-send">Create</button>'
  + '<button type="button" id="tasking-close" data-bs-dismiss="modal">Cancel</button></div></div></div>';
const form = JSON.stringify({ msg: '<form id="host-deploy-multi-form" method="post" action="?sub=deployMulti"></form>'
  + '<form id="group-deploy-form" method="post" action="?sub=deploy&post=1">'
  + '<input type="radio" name="scheduleType" value="instant" checked><input type="radio" name="scheduleType" value="single"></form>' });
const conflict = (id, host, name) => ({
  host: { id: host, name },
  existingTask: { id, typeId: 1, typeLabel: 'Deploy', stateId: 1, stateLabel: 'Queued', createdAt: null },
  actions: { cancel: true, cancelConfirmation: 'rev-' + id, cancelWarning: 'warning-' + id },
});
const labels = {};
['requested', 'host', 'task', 'type', 'state', 'created', 'noAnswer', 'selectFirst', 'onlyHosts', 'pick', 'pickCancel', 'cancel', 'leaveOut', 'close', 'retry', 'excludeAll', 'replaceAll', 'others',
  'canceled', 'selection'].forEach((key) => { labels[key] = 'L-' + key; });
labels.canceled = '%d canceled';
labels.kept = '%d kept';
const refusal = (more) => Object.assign({
  code: 'task.active_conflict', error: 'busy', title: 'Task Conflict', labels,
  requestedTask: { typeId: 1, typeLabel: 'Deploy' }, targetHostIds: [1, 2, 3],
  conflicts: [conflict(10, 1, '<b>lab-1</b>'), conflict(11, 2, 'lab-2')], canExcludeAll: true, canReplaceAll: true,
}, more);

const load = async (html) => {
  const win = fog.open(html || body, { address: '?node=group', tables: true });
  ['bootstrap5.bundle.min.js', 'fog/bootstrap-jquery-shim.js'].forEach(
    (file) => win.eval(fs.readFileSync(js + file, 'utf8')));
  const { $ } = win;
  const page = { win, $, sent: [], said: [], answers: [], asked: [], errors: [], id: (id) => win.document.getElementById(id) };
  win.addEventListener('error', (e) => page.errors.push(e.message));
  win.Pace = { track: (fn) => fn(), ignore: (fn) => fn() };
  win.Common.id = 7;
  win.Common.node = 'group';
  win.Common.iCheck = () => {};
  win.confirm = (text) => { page.asked.push(text); return page.says !== false; };
  $.notify = (title, text, type) => { page.said.push([title, text, type]); };
  page.toasts = [];
  $.notifyFromAPI = (data) => { page.toasts.push(data); };
  ['select2', 'inputmask', 'slider', 'datetimepicker', 'cron'].forEach((widget) => {
    $.fn[widget] = function() { return this; };
  });
  $.ajaxTransport('+*', (request) => ({
    send: (headers, complete) => {
      const answer = (status, text) => complete(status, status < 300 ? 'OK' : 'Refused', { text }, 'Content-Type: application/json');
      // The saved layout of the table is not a request of the dialog.
      if (request.type.toUpperCase() === 'GET' || !/sub=(deploy|active)/.test(request.url)) {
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
  page.rows = () => $('#task-blocked-table tbody tr').toArray();
  page.pick = async (i) => { page.rows()[i].cells[0].click(); await settle(win); };
  page.refused = async (more) => {
    await page.open();
    page.answers.push([409, refusal(more)]);
    await page.click(page.id('tasking-send'));
  };
  return page;
};
const listBody = '<input id="queueTask"><a class="queuetaskitem" href="#" data-type="1" data-access="both">Deploy</a>'
  + '<div class="modal fade" id="queueTaskModal" tabindex="-1"><div class="modal-dialog"><div class="modal-content">'
  + '<div id="queue-task-picker"></div><div id="queue-task-form-holder"></div><button type="button" id="queueTaskSend">Create</button></div></div></div>';
// The host list page. Its table is a stand-in with the hosts 1 to 3 ticked.
const loadList = async () => {
  const page = await load(listBody);
  const { win, $ } = page;
  const table = new Proxy(() => table, { get: (target, name) => (name === 'then' ? undefined : table) });
  $.fn.registerTable = () => table;
  $.getSelectedIds = () => [1, 2, 3];
  $.wireTaskSchedule = $.bindMulticastGeneration = () => {};
  win.eval(fs.readFileSync(js + 'fog/host/fog.host.list.js', 'utf8'));
  $('#queueTaskModal').modal('show');
  await settle(win);
  await page.click($('.queuetaskitem')[0]);
  return page;
};
const doc = (page) => page.win.document;
const off = (page, id) => page.id(id).disabled;

(async () => {
  let page = await load();
  await page.refused();
  check('the dialog opens over the form', [true, true], [page.isOpen('task-blocked-modal'), page.isOpen('task-modal')]);
  check('a name is text, never markup', [0, true],
    [page.$('#task-blocked-table b').length, page.rows()[0].textContent.includes('<b>lab-1</b>')]);
  check('the list is a standard table with no button in a row', [true, 2, 0], [page.$.fn.dataTable.isDataTable('#task-blocked-table'),
    page.rows().length, page.$('#task-blocked-table tbody button').length]);
  check('a row links to its task', '#10', page.$(page.rows()[0]).find('a[href*="taskId=10"]').text());
  check('red, amber, gray below the list, all on the left', ['btn btn-danger float-start', 'btn btn-warning float-start', 'btn btn-secondary float-start'],
    page.$('#task-blocked-modal .btn-actionbox button').map((i, el) => el.className).get());
  check('Close is an outline on the left', 'btn btn-outline-secondary float-start', page.id('task-blocked-close').className);
  check('one primary, on the right of the footer', ['btn btn-primary float-end', 1],
    [page.$('#task-blocked-modal .modal-footer button').last().attr('class'), page.$('#task-blocked-modal .btn-primary').length]);
  check('nothing to cancel before a row is selected, and a hint says why', [true, true, 'L-selectFirst'],
    [off(page, 'task-blocked-cancel'), off(page, 'task-blocked-leave-out'), page.id('task-blocked-cancel').title]);
  check('no sentence about other tasks', null, page.id('task-blocked-others'));
  check('the form button says retry', 'L-retry', page.id('tasking-send').textContent);

  await page.pick(0);
  check('a click selects a row', [true, false], [page.rows()[0].classList.contains('selected'), off(page, 'task-blocked-cancel')]);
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
  check('the dialog has the focus again, so Esc closes it', 'task-blocked-modal', doc(page).activeElement.id);
  check('no note about left out hosts', null, page.id('task-kept-hosts'));
  check('one message says how many', ['L-cancel', '1 canceled', 'success'], page.said[0]);
  await page.pick(0);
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
  await page.pick(0);
  await page.pick(1);
  page.answers.push([202, { msg: 'ok' }], [409, { code: 'task.confirmation_changed', error: 'changed', title: 'Task Cancel Fail' }]);
  await page.click(page.id('task-blocked-cancel'));
  check('two tasks are two requests, and a changed one closes the list', [3, false], [page.sent.length, page.isOpen('task-blocked-modal')]);
  check('the message names the host that was refused', 'lab-2: changed', page.said[0][1].split('\n')[1]);
  check('the table goes with its dialog', 0, page.$.fn.dataTable.tables().length);
  await page.click(page.id('tasking-close'));
  check('Cancel gives the button its text back', 'Create', page.id('tasking-send').textContent);
  await page.open();
  check('and the next form has it', 'Create', page.id('tasking-send').textContent);

  page = await load();
  await page.refused();
  await page.pick(0);
  await page.click(page.id('task-blocked-leave-out'));
  check('leaving a host out sends nothing', [1, false], [page.sent.length, page.isOpen('task-blocked-modal')]);
  check('the message has the title of the dialog', { title: 'Task Conflict', msg: 'L-selection' }, page.toasts.slice(-1)[0]);
  check('the form says how many hosts are left', '2 kept', page.$('#group-deploy-form #task-kept-hosts').text());
  page.$('input[name="scheduleType"][value="single"]').prop('checked', true).trigger('change');
  check('another schedule drops the choice of hosts', 0, page.$('input[name="targetHostIds"],#task-kept-hosts').length);

  for (const [button, choice] of [['task-blocked-exclude-all', 'exclude'], ['task-blocked-replace-all', 'replace']]) {
    page = await load();
    await page.refused();
    await page.click(page.id(button));
    check(choice + ': the form is posted again with the choice', [2, choice, false, false],
      [page.sent.length, page.sent[1].get('conflicts'), page.isOpen('task-blocked-modal'), page.isOpen('task-modal')]);
  }

  // The answer stays for the question that comes next.
  page = await load();
  await page.refused();
  page.answers.push([409, { splits: [{ name: 'a', hosts: 1, share: 'x' }], title: 't', error: 'e', labels: { start: 'go' } }]);
  await page.click(page.id('task-blocked-exclude-all'));
  await page.click(page.id('task-split-start'));
  check('two questions, and both answers go out', ['exclude', '1'], [page.sent[2].get('conflicts'), page.sent[2].get('splitByStorageGroup')]);

  page = await load();
  await page.refused({ targetHostIds: [1, 2] });
  await page.pick(0);
  check('one of two hosts can be left out', false, off(page, 'task-blocked-leave-out'));
  await page.pick(1);
  check('not all, and the hint says why', [true, 'L-onlyHosts', false],
    [off(page, 'task-blocked-leave-out'), page.id('task-blocked-leave-out').title, off(page, 'task-blocked-cancel')]);

  page = await load();
  await page.refused({ otherConflicts: true, canReplaceAll: false });
  check('hidden tasks get one sentence', 'L-others', (page.id('task-blocked-others') || {}).textContent);
  check('no replace without the right', null, page.id('task-blocked-replace-all'));
  page = await load();
  await page.refused({ conflicts: undefined, targetHostIds: undefined, requestedTask: undefined });
  check('hidden tasks alone still leave the choice', [true, 'L-others', 0],
    [page.isOpen('task-blocked-modal'), (page.id('task-blocked-others') || {}).textContent, page.rows().length]);
  check('no script error at the end', [], page.errors);

  page = await loadList();
  const hidden = { conflicts: undefined, targetHostIds: undefined, requestedTask: undefined, canReplaceAll: false };
  page.answers.push([409, refusal(hidden)], [409, { splits: [{ name: 'a' }], title: 't', error: 'e', labels: { start: 'go' } }],
    [500, { error: 'e' }]);
  await page.click(page.id('queueTaskSend'));
  check('host list: hidden tasks alone leave one way on', [1, true], [page.sent.length, page.isOpen('task-blocked-modal')]);
  await page.click(page.id('task-blocked-exclude-all'));
  check('it posts again with the choice', [2, 'exclude', '1'], [page.sent.length, page.sent[1].get('conflicts'), page.sent[1].get('reportTaskConflicts')]);
  await page.click(page.id('task-split-start'));
  check('and keeps it for the next question', ['exclude', '1'], [page.sent[2].get('conflicts'), page.sent[2].get('splitByStorageGroup')]);
  page.answers.push([409, refusal(hidden)]);
  await page.click(page.id('queueTaskSend'));
  check('the next click asks again', [4, null, true], [page.sent.length, page.sent[3].get('conflicts'), page.isOpen('task-blocked-modal')]);
  check('no script error in the host list', [], page.errors);
  finish();
})().catch((e) => { console.log('FAIL: ' + e.stack.slice(0, 2000)); process.exit(1); });
NODEEOF
