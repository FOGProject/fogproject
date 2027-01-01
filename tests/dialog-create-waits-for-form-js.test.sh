#!/bin/bash
#
# Create stays off until the form of its dialog is there (#4629).
#
# The dialogs "Create new tasking" and "Create New ..." open before their form
# arrives. This runs the real fog.common.js, fog.host.edit.js and
# fog.task.list.js in jsdom (tests/lib/fog-page.js) on the real Bootstrap. Only
# the server, the widgets and the tables are stand-ins. The server holds each
# form until the test gives it out, so the test can click in between.
#
# Usage: bash tests/dialog-create-waits-for-form-js.test.sh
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

const dialog = (id, holder, close, send) => '<div class="modal fade" id="' + id + '" tabindex="-1">'
  + '<div class="modal-dialog"><div class="modal-content"><h4><span class="task-name"></span></h4>'
  + '<div id="' + holder + '"></div>'
  + '<button type="button" id="' + send + '">Create</button>'
  + '<button type="button" id="' + close + '" data-bs-dismiss="modal">Cancel</button></div></div></div>';
const taskDialog = dialog('task-modal', 'task-form-holder', 'tasking-close', 'tasking-send');
const taskForm = (id) => JSON.stringify({ msg: '<form id="' + id + '" method="post" action="?sub=deploy&post=1">'
  + '<input type="hidden" name="scheduleType" value="instant"></form>' });

// The three loaders of the task dialog, and the dialog of an association tab.
const places = {
  'group task': {
    node: 'group',
    body: taskDialog,
    form: taskForm('group-deploy-form'),
    open: ({ $ }) => $.openGroupTaskForm('Deploy', '?node=group&sub=deploy&id=7&type=1'),
  },
  'host task': {
    node: 'host',
    body: '<table id="host-tasks-table"><tbody><tr><td>'
      + '<a href="?node=host&sub=deploy&id=7&type=1" class="taskitem">Deploy</a></td></tr></tbody></table>' + taskDialog,
    script: 'fog/host/fog.host.edit.js',
    form: taskForm('host-deploy-form'),
    open: ({ $ }) => $('.taskitem')[0].click(),
  },
  'run again': {
    node: 'task',
    body: '<div class="card"><input type="hidden" id="task-initial-tab" value="recent">'
      + '<ul class="nav-tabs"><li><a class="nav-link active" role="tab" href="#recent">Recent</a></li></ul>'
      + '<div id="active"></div><div id="recent" class="active"><table id="recent-tasks-table"></table>'
      + '<input type="hidden" id="recent-run-config" data-types="1,2">'
      + '<button type="button" id="recent-run-again">Run this task again</button></div></div>' + taskDialog,
    script: 'fog/task/fog.task.list.js',
    form: taskForm('host-deploy-form'),
    open: ({ $ }) => $('#recent-run-again')[0].click(),
  },
  'association': {
    node: 'host',
    body: '<button type="button" id="host-group-create" data-create-node="group" data-assoc-action="?sub=assoc">New</button>'
      + dialog('host-group-createModal', 'host-group-create-form', 'host-group-create-cancel', 'host-group-create-send'),
    form: '<form id="create-form" method="post" action="?node=group&sub=add"><input id="group" name="group" value="lab"></form>',
    wire: (page) => page.$.registerCreateAndAssociate('host-group', null,
      { onForm: () => { page.offInForm = page.send.disabled; } }),
    open: ({ $ }) => $('#host-group-create')[0].click(),
    ids: ['host-group-createModal', 'host-group-create-form', 'host-group-create-cancel', 'host-group-create-send'],
  },
};
const taskIds = ['task-modal', 'task-form-holder', 'tasking-close', 'tasking-send'];

// fog.settle(), and then until each closed dialog has lost its backdrop:
// Bootstrap sends hidden.bs.modal only then.
const settle = async (win) => {
  await fog.settle(win);
  await fog.until(() => win.$('.modal-backdrop').length === win.$('.modal.show').length);
};

const load = (name) => {
  const place = places[name];
  const win = fog.open(place.body, { address: '?node=' + place.node, tables: true });
  ['bootstrap5.bundle.min.js', 'fog/bootstrap-jquery-shim.js'].forEach(
    (file) => win.eval(fs.readFileSync(js + file, 'utf8')));
  const { $ } = win;
  const [modal, holder, cancel, send] = (place.ids || taskIds).map((id) => win.document.getElementById(id));
  // forms: each request for a form, held. sent: each other request of a click.
  const page = { win, $, modal, holder, cancel, send, forms: [], sent: [], aborted: 0, hidden: 0, answers: [], errors: [] };
  win.addEventListener('error', (e) => page.errors.push(e.message));
  win.Pace = { track: (fn) => fn(), ignore: (fn) => fn() };
  win.Common.id = 7;
  win.Common.node = place.node;
  win.Common.iCheck = () => {};
  $.notify = $.notifyFromAPI = () => {};
  ['select2', 'inputmask', 'slider', 'datetimepicker', 'cron'].forEach((widget) => {
    $.fn[widget] = function() { return this; };
  });
  const row = { hostid: 3, typeID: 1, hostname: 'lab', tasktypename: 'Deploy' };
  const table = {
    rows: () => ({ ids: () => ({ toArray: () => [] }), data: () => [], count: () => 0, deselect: () => {} }),
    row: () => ({ data: () => row }),
    table: () => ({ container: () => win.document.createElement('div'), node: () => win.document.createElement('table') }),
    page: { info: () => ({ recordsDisplay: 0 }) },
    ajax: { params: () => ({}), reload: () => {} },
    on: () => table,
    off: () => table,
    search: () => table,
    draw: () => table,
  };
  $.fn.registerTable = () => table;
  let quiet = true;
  $.ajaxTransport('+*', (request) => ({
    send: (headers, complete) => {
      const answer = (status, body, type) => complete(status, status < 300 ? 'OK' : 'Refused', { text: body },
        'Content-Type: ' + (type || 'application/json'));
      if (request.type.toUpperCase() === 'GET' && /sub=(deploy|addModal)/.test(request.url)) {
        page.forms.push(answer);
        return;
      }
      // What the scripts read by themselves.
      if (quiet || /sub=getTaskCounts/.test(request.url)) {
        answer(200, '{}');
        return;
      }
      page.sent.push(request);
      const [status, body] = page.answers.shift() || [201, { msg: 'ok', object: { id: 5 } }];
      answer(status, JSON.stringify(body));
    },
    abort: () => { page.aborted++; },
  }));
  if (place.script) {
    win.eval(fs.readFileSync(js + place.script, 'utf8'));
  }
  if (place.wire) {
    place.wire(page);
  }
  quiet = false;
  $(modal).on('hidden.bs.modal', () => { page.hidden++; });

  page.isOpen = () => modal.classList.contains('show');
  page.off = () => send.disabled;
  page.open = async () => { place.open(page); await settle(win); };
  page.click = async (el) => { el.click(); await settle(win); };
  // Gives out the form that was asked for last.
  page.give = async (body = place.form) => {
    page.forms[page.forms.length - 1](200, body, body[0] === '<' ? 'text/html' : undefined);
    await settle(win);
  };
  page.refuse = async () => {
    page.forms[page.forms.length - 1](400, JSON.stringify({ error: 'Assigned image is <b>invalid</b>' }));
    await settle(win);
  };
  page.handlers = () => (($._data(send, 'events') || {}).click || []).length;
  page.field = (i, name) => {
    const { data } = page.sent[i];
    return typeof data === 'string' ? new win.URLSearchParams(data).get(name) : data.get(name);
  };
  return page;
};

const parts = [];
const part = (name, run) => parts.push(async () => {
  const page = load(name);
  const has = (what, want, got) => check(name + ': ' + what, want, got);
  await run(page, has);
  has('no script error', [], page.errors);
});

// ------------------------------------------------------------- all four places
Object.keys(places).forEach((name) => {
  part(name, async (page, has) => {
    await page.open();
    has('the dialog is open and asked for one form', [true, 1], [page.isOpen(), page.forms.length]);
    has('off while the form loads', true, page.off());
    has('Cancel is on while the form loads', false, page.cancel.disabled);
    await page.click(page.send);
    has('an early click sends no request', 0, page.sent.length);
    await page.give();
    has('on when the form is there', [false, 1], [page.off(), page.$(page.holder).find('form').length]);
    has('Cancel is on with the form', false, page.cancel.disabled);
    await page.click(page.cancel);
    has('Cancel closes the dialog with the form', [false, 1], [page.isOpen(), page.hidden]);
  });

  part(name, async (page, has) => {
    await page.open();
    await page.refuse();
    has('off after a failure', [true, true], [page.isOpen(), page.off()]);
    has('Cancel is on after a failure', false, page.cancel.disabled);
    await page.click(page.send);
    has('a click after a failure sends no request', 0, page.sent.length);
    await page.click(page.cancel);
    has('Cancel closes the dialog after a failure', false, page.isOpen());
    await page.open();
    has('the next open asks for the form again', 2, page.forms.length);
    await page.give();
    has('a form that loads after a failure turns it on', false, page.off());
  });
});

// ------------------------------------------------------------- the task dialog
['group task', 'host task', 'run again'].forEach((name) => {
  part(name, async (page, has) => {
    await page.open();
    await page.give();
    await page.click(page.send);
    has('one click, one post, and the dialog closes', [1, false], [page.sent.length, page.isOpen()]);
    for (const time of ['second', 'third']) {
      await page.open();
      has('off again on the ' + time + ' open', [true, true], [page.isOpen(), page.off()]);
      await page.give();
      has('on again on the ' + time + ' open', false, page.off());
      if (time === 'second') {
        await page.click(page.cancel);
      }
    }
    has('one handler after three opens', 1, page.handlers());
    await page.click(page.send);
    has('one click, one post after three opens', 2, page.sent.length);
  });

  part(name, async (page, has) => {
    await page.open();
    await page.refuse();
    has('the dialog shows the reason as text', ['Assigned image is <b>invalid</b>', 0],
      [page.$(page.holder).text(), page.$(page.holder).find('b').length]);
  });

  part(name, async (page, has) => {
    let other = 0;
    page.$(page.send).on('click', () => { other++; });
    await page.open();
    await page.give();
    await page.click(page.cancel);
    await page.open();
    has('a handler of someone else stays', 1, page.handlers());
    await page.click(page.send);
    has('and does not run while the form loads', 0, other);
  });

  part(name, async (page, has) => {
    await page.open();
    await page.click(page.cancel);
    has('Cancel closes the dialog while the form loads', [false, 1], [page.isOpen(), page.hidden]);
    has('and stops the request one time', 1, page.aborted);
    has('stays off after a close', true, page.off());
    await page.open();
    has('the next open asks for the form again', [true, 2], [page.isOpen(), page.forms.length]);
    has('and is off until it is there', true, page.off());
    await page.give();
    has('and is on then', [false, 1], [page.off(), page.$(page.holder).find('form').length]);
  });
});

part('group task', async (page, has) => {
  page.answers = [[409, { title: 'Busy', conflicts: [{ hostName: 'lab', typeName: 'Deploy', cancelable: true }], canReplace: true }]];
  await page.open();
  await page.give();
  await page.click(page.send);
  const question = page.win.document.getElementById('task-conflict-modal');
  has('a 409 asks its question over the open dialog', [true, true, 1],
    [!!question && question.classList.contains('show'), page.isOpen(), page.sent.length]);
  await page.click(page.win.document.getElementById('task-conflict-exclude'));
  has('and the answer posts the form again', [2, 'exclude', false], [page.sent.length, page.field(1, 'conflicts'), page.isOpen()]);
});

// ------------------------------------------- the dialog of an association tab
part('association', async (page, has) => {
  await page.open();
  await page.give();
  has('off until the script of the form has run', true, page.offInForm);
  await page.click(page.send);
  has('one click posts the form and then the association, once', ['?node=group&sub=add', '?sub=assoc'],
    page.sent.map((request) => request.url.replace(/&_=.*/, '')));
  has('and closes the dialog', false, page.isOpen());
  page.send.disabled = true;
  await page.open();
  has('a later open does not ask again and does not change the button', [1, true], [page.forms.length, page.off()]);
});

part('association', async (page, has) => {
  await page.open();
  await page.click(page.cancel);
  has('Cancel closes the dialog while the form loads, and the request goes on', [false, 0], [page.isOpen(), page.aborted]);
  has('off until the form arrives', true, page.off());
  await page.give();
  has('on when the form arrives in the closed dialog', false, page.off());
  await page.open();
  has('and the next open has the form', [1, false, 1], [page.forms.length, page.off(), page.$(page.holder).find('form').length]);
});

part('association', async (page, has) => {
  await page.open();
  await page.give('<p>no form</p>');
  has('off when the answer has no form', true, page.off());
  await page.click(page.cancel);
  await page.open();
  await page.give();
  has('and on when the next open gets one', false, page.off());
});

(async () => {
  for (const run of parts) {
    await run();
  }
  finish();
})().catch((e) => { console.log('FAIL: ' + e.stack.slice(0, 2000)); process.exit(1); });
NODEEOF
