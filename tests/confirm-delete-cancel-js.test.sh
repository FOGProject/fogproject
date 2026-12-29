#!/bin/bash
#
# After Cancel or Escape, a delete dialog of fog.common.js never deletes, also
# while it fades (#4263).
#
# Runs the real fog.common.js on the real Bootstrap in jsdom
# (tests/lib/fog-page.js). Only $.ajax and the grid are made here. Each step
# waits for an event of the dialog, not for a time. The one timed wait is for a
# second callback that must not come.
#
# Usage: bash tests/confirm-delete-cancel-js.test.sh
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

// The markup of FOGPage::makeModal().
const dialog = (id, confirm) => '<div class="modal fade" style="display: none;" id="' + id + '" tabindex="-1">'
  + '<div class="modal-dialog"><div class="modal-content"><div class="modal-body"></div><div class="modal-footer">'
  + '<button type="button" class="cancel" data-bs-dismiss="modal">Cancel</button>'
  + '<button type="button" id="' + confirm + '">Delete {0} {node}</button></div></div></div></div>';

// Each dialog: what opens it, and its elements.
const kinds = {
  'Delete selected': { modal: 'deleteModal', confirm: 'confirmDeleteModal' },
  'Delete on an edit page': { modal: 'deleteModal', confirm: 'confirmDeleteModal' },
  'Remove selected': { modal: 'hostDelModal', confirm: 'confirmhostDeleteModal' },
};

// A page with every dialog. A request stays open until answer().
const open = async () => {
  const win = fog.open('<style>.fade, .modal-dialog { transition-duration: 0.2s; transition-delay: 0s; }</style>'
    + '<form id="general-form"></form><button id="general-delete"></button>'
    + '<button id="a-host-send"></button><button id="a-host-remove"></button>'
    + dialog('deleteModal', 'confirmDeleteModal') + dialog('hostDelModal', 'confirmhostDeleteModal')
    + dialog('oneModal', 'confirmOne') + dialog('twoModal', 'confirmTwo'));
  ['bootstrap5.bundle.min.js', 'fog/bootstrap-jquery-shim.js'].forEach(
    (file) => win.eval(fs.readFileSync(js + file, 'utf8')));
  const { $ } = win;
  const requests = [];
  const page = { win, $, requests, id: (id) => win.document.getElementById(id) };
  win.Pace.track = (send) => send();
  $.ajax = (url, options) => { requests.push(options); };
  page.answer = () => requests[requests.length - 1].success({ msg: 'Done', title: 'Done' });
  const grid = new Proxy({}, { get: (t, key) => key === 'toArray' ? () => [1, 2, 3] : () => grid });
  page.grid = grid;
  $.fn.registerTable = () => grid;
  // fog.common.js finds the shared dialog when the page is ready.
  await new Promise((ready) => $(ready));

  // A native listener: registerModal() removes the jQuery ones. A dialog that
  // never closes is an answer, one that never opens is a broken test.
  page.next = (id, event) => new Promise((done, fail) => {
    const late = setTimeout(() => event === 'hidden' ? done(false) : fail(new Error(id + ': no ' + event)), 10000);
    page.id(id).addEventListener(event + '.bs.modal', () => { clearTimeout(late); done(true); }, { once: true });
  });
  // The dialog is on screen, and its fade-in has not ended.
  page.fadesIn = (id) => new Promise((done) => {
    const seen = new win.MutationObserver(() => {
      if (page.id(id).classList.contains('show')) {
        seen.disconnect();
        done();
      }
    });
    seen.observe(page.id(id), { attributes: true });
  });
  page.escape = (target) => target.dispatchEvent(
    new win.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
  page.isOpen = (id) => page.id(id).classList.contains('show');
  return page;
};

// A page with one kind of dialog, and how a user works with it.
const start = async (kind) => {
  const page = await open();
  const { $, id } = page;
  const { modal, confirm } = kinds[kind];
  let ask = () => $.deleteSelected(page.grid);
  if (kind === 'Delete on an edit page') {
    $.registerGeneralTab({ formSel: '#general-form' });
    ask = () => id('general-delete').click();
  }
  if (kind === 'Remove selected') {
    $.registerAssociationTab({ slug: 'a-host', item: 'host', sub: 'getHostsList' });
    id('a-host-remove').disabled = false;
    ask = () => id('a-host-remove').click();
  }
  return Object.assign(page, {
    modal,
    ask,
    show: () => { const shown = page.next(modal, 'shown'); ask(); return shown; },
    showing: () => { const fading = page.fadesIn(modal); ask(); return fading; },
    confirm: () => id(confirm).click(),
    cancel: () => id(modal).querySelector('.cancel').click(),
    closed: () => page.next(modal, 'hidden'),
    beside: () => ['mousedown', 'click'].forEach((type) => id(modal).dispatchEvent(
      new page.win.MouseEvent(type, { bubbles: true }))),
  });
};

// What each dialog must do. Every part has its own page, so they run together.
const parts = (kind) => {
  const is = (name, want, got) => check(kind + ': ' + name, want, got);

  const cancelInFadeOut = async () => {
    const page = await start(kind);
    await page.show();
    let closed = page.closed();
    page.cancel();
    page.confirm();
    is('Cancel, then confirm in the fade-out: closed, no request', [true, 0], [await closed, page.requests.length]);
    page.requests.length = 0;
    await page.show();
    page.confirm();
    is('the next open can delete', 1, page.requests.length);
    closed = page.closed();
    page.answer();
    is('and the dialog closes after the one request', [true, 1], [await closed, page.requests.length]);
    await page.show();
    page.confirm();
    is('and so can an open after a delete', 2, page.requests.length);
  };

  const escapeInFadeOut = async () => {
    const page = await start(kind);
    await page.show();
    const closed = page.closed();
    page.escape(page.win.document.activeElement);
    page.confirm();
    is('Escape, then confirm in the fade-out: closed, no request', [true, 0], [await closed, page.requests.length]);
  };

  const inFadeIn = (name, cancel) => async () => {
    const page = await start(kind);
    const shown = page.next(page.modal, 'shown');
    await page.showing();
    const closed = page.closed();
    cancel(page);
    page.confirm();
    await shown;
    page.confirm();
    is(name + ' in the fade-in, then confirm: closed, no request', [true, 0], [await closed, page.requests.length]);
  };

  const confirmTwice = async () => {
    const page = await start(kind);
    const shown = page.next(page.modal, 'shown');
    await page.showing();
    page.confirm();
    await shown;
    page.confirm();
    is('confirm in the fade-in, then again after it: one request', 1, page.requests.length);
  };

  const fastAnswer = async () => {
    const page = await start(kind);
    const closed = page.closed();
    await page.showing();
    page.confirm();
    page.answer();
    is('an answer in the fade-in closes the dialog, one request', [true, 1], [await closed, page.requests.length]);
  };

  // A double click on the button that opens the dialog lands beside it.
  const clickBeside = async () => {
    const page = await start(kind);
    const shown = page.next(page.modal, 'shown');
    await page.showing();
    page.beside();
    await shown;
    page.confirm();
    is('a click beside the dialog in the fade-in is not a cancel', [true, 1],
      [page.isOpen(page.modal), page.requests.length]);
  };

  const closeBeside = async () => {
    const page = await start(kind);
    await page.show();
    const closed = page.closed();
    page.beside();
    page.confirm();
    is('a click beside the open dialog, then confirm: closed, no request', [true, 0],
      [await closed, page.requests.length]);
  };

  // The question comes again in the fade-out, and turns the buttons on.
  const askAgain = async () => {
    const page = await start(kind);
    await page.show();
    const closed = page.closed();
    page.cancel();
    page.ask();
    page.confirm();
    is('Cancel, then ask again and confirm in the fade-out: closed, no request', [true, 0],
      [await closed, page.requests.length]);
  };

  return [cancelInFadeOut, escapeInFadeOut, inFadeIn('Cancel', (page) => page.cancel()),
    inFadeIn('Escape', (page) => page.escape(page.win.document.body)), confirmTwice, fastAnswer, clickBeside,
    closeBeside, askAgain];
};

const callbacks = async () => {
  const page = await open();
  const { $, id } = page;
  let calls = [];
  const ask = () => { calls = []; $.confirmDelete(1, (err) => calls.push(err)); };
  const settle = () => new Promise((done) => setTimeout(done, 500));
  const shown = () => page.next('deleteModal', 'shown');
  const hidden = () => page.next('deleteModal', 'hidden');
  const cancel = () => id('deleteModal').querySelector('.cancel').click();

  ask();
  await shown();
  let closed = hidden();
  cancel();
  await closed;
  await settle();
  check('the callback after a cancel', ['closed'], calls);

  ask();
  closed = hidden();
  cancel();
  await closed;
  await settle();
  check('the callback after a cancel in the fade-in', ['closed'], calls);

  ask();
  await shown();
  closed = hidden();
  id('confirmDeleteModal').click();
  $.finishConfirmDelete('#deleteModal');
  await closed;
  await settle();
  check('the callback after a delete', [null, 'closed'], calls);
};

const twoDialogs = async () => {
  const page = await open();
  const { $, id } = page;
  const ask = (name) => {
    const shown = page.next(name + 'Modal', 'shown');
    $.deleteSelected(page.grid, null, {
      modal: '#' + name + 'Modal',
      confirmSel: '#confirm' + (name === 'one' ? 'One' : 'Two'),
    });
    return shown;
  };
  await ask('one');
  await ask('two');
  id('oneModal').querySelector('.cancel').click();
  check('a cancel in one dialog leaves the confirm button of the other on', [true, false],
    [id('confirmOne').disabled, id('confirmTwo').disabled]);
  id('confirmTwo').click();
  check('and the other can delete', 1, page.requests.length);
};

const guard = async () => {
  const page = await open();
  const { $, id } = page;
  const one = () => $.guardConfirm($('#oneModal'), $('#confirmOne'));
  const first = one();
  const other = $.guardConfirm($('#twoModal'), $('#confirmTwo'));
  check('guardConfirm: canceled before the first open', [true, true], [first.canceled(), other.canceled()]);
  const second = one();
  let shown = page.next('oneModal', 'shown');
  $('#oneModal').modal('show');
  check('guardConfirm: a second call, then an open, clears both', [false, false],
    [first.canceled(), second.canceled()]);
  check('guardConfirm: an open clears only its own dialog', true, other.canceled());
  await shown;
  one();
  check('guardConfirm: a call in an open dialog keeps its state', false, first.canceled());
  const closed = page.next('oneModal', 'hidden');
  page.escape(page.win.document.body);
  check('guardConfirm: Escape cancels for both, and only that dialog', [true, true, true, false],
    [first.canceled(), second.canceled(), id('confirmOne').disabled, id('confirmTwo').disabled]);
  await closed;

  // Escape belongs to a dialog only while it is open.
  id('confirmOne').disabled = false;
  page.escape(page.win.document.body);
  check('guardConfirm: a closed dialog does not read Escape', false, id('confirmOne').disabled);

  // The first dialog still reads Escape after the guard of another one.
  shown = page.next('twoModal', 'shown');
  $('#twoModal').modal('show');
  const hidden = page.next('twoModal', 'hidden');
  page.escape(page.win.document.body);
  check('guardConfirm: each dialog has its own Escape', [true, true], [other.canceled(), await hidden]);

  check('guardConfirm: with no dialog it is canceled, and does not throw', true, $.guardConfirm($(), $()).canceled());
};

// A part that throws is a failure, and the others still run.
const run = (name, part) => part().catch((e) => check(name + ' runs', 'no error', String(e)));

(async () => {
  await Promise.all([
    ...Object.keys(kinds).flatMap((kind) => parts(kind).map((part) => run(kind, part))),
    run('callbacks', callbacks),
    run('two dialogs', twoDialogs),
    run('guardConfirm', guard),
  ]);
  finish();
})();
NODEEOF
