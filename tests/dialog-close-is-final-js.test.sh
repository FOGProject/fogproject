#!/bin/bash
#
# After Cancel, Escape or a close by the page, no click in a dialog counts any
# more, also while the dialog fades.
#
# Runs the real bootstrap-jquery-shim.js and fog.common.js on the real Bootstrap
# and bootbox in jsdom (tests/lib/fog-page.js). The dialog here is a plain one:
# its page has no guard of its own. Each step waits for an event of the dialog.
#
# Usage: bash tests/dialog-close-is-final-js.test.sh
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

const open = () => {
  const win = fog.open('<style>.fade, .modal-dialog { transition-duration: 0.2s; transition-delay: 0s; }</style>'
    + '<button id="page">Page</button>'
    + '<div class="modal fade" id="ask" tabindex="-1" style="display: none;"><div class="modal-dialog"><div class="modal-content">'
    + '<form id="form"><input id="field"></form>'
    + '<button type="button" id="cancel" data-bs-dismiss="modal">Cancel</button>'
    + '<button type="button" id="go">Delete</button></div></div></div>');
  ['bootstrap5.bundle.min.js', 'bootbox.min.js', 'fog/bootstrap-jquery-shim.js'].forEach(
    (file) => win.eval(fs.readFileSync(js + file, 'utf8')));
  const { $ } = win;
  const page = { win, $, sent: 0, canceled: 0, id: (id) => win.document.getElementById(id) };
  $('#go').on('click', () => { page.sent++; });
  $('#cancel').on('click', () => { page.canceled++; });
  $('#form').on('submit', (e) => { e.preventDefault(); page.sent++; });
  page.next = (el, event) => new Promise((done) => {
    const late = setTimeout(() => done(false), 5000);
    el.addEventListener(event + '.bs.modal', () => { clearTimeout(late); done(true); }, { once: true });
  });
  // The dialog is on screen, and its fade-in has not ended.
  page.fadesIn = (el) => new Promise((done) => {
    const seen = new win.MutationObserver(() => {
      if (el.classList.contains('show')) {
        seen.disconnect();
        done();
      }
    });
    seen.observe(el, { attributes: true });
  });
  page.key = (target, key) => target.dispatchEvent(new win.KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }));
  page.beside = (el) => ['mousedown', 'click'].forEach((type) => el.dispatchEvent(new win.MouseEvent(type, { bubbles: true })));
  page.submit = () => page.id('form').dispatchEvent(new win.Event('submit', { bubbles: true, cancelable: true }));
  page.ask = page.id('ask');
  page.show = async () => { const shown = page.next(page.ask, 'shown'); $('#ask').modal('show'); await shown; };
  page.showing = async () => { const fading = page.fadesIn(page.ask); $('#ask').modal('show'); await fading; };
  page.isOpen = () => page.ask.classList.contains('show');
  return page;
};

const closes = {
  'Cancel': (page) => page.id('cancel').click(),
  'Escape': (page) => page.key(page.isOpen() && page.ask.contains(page.win.document.activeElement)
    ? page.win.document.activeElement : page.win.document.body, 'Escape'),
  "modal('hide')": (page) => page.$('#ask').modal('hide'),
  '$.hideModal()': (page) => page.$.hideModal('#ask'),
};
const parts = [];
Object.keys(closes).forEach((name) => {
  parts.push(async () => {
    const page = open();
    await page.showing();
    const hidden = page.next(page.ask, 'hidden');
    const shown = page.next(page.ask, 'shown');
    closes[name](page);
    page.id('go').click();
    page.submit();
    await shown;
    page.id('go').click();
    check(name + ' in the fade-in: the dialog closes, and nothing is sent', [true, 0], [await hidden, page.sent]);
    await page.show();
    page.id('go').click();
    page.submit();
    check(name + ' in the fade-in: the next opening works', [true, 2], [page.isOpen(), page.sent]);
  });
  parts.push(async () => {
    const page = open();
    await page.show();
    const hidden = page.next(page.ask, 'hidden');
    closes[name](page);
    page.id('go').click();
    page.submit();
    check(name + ', then a click in the fade-out: nothing is sent', [true, 0], [await hidden, page.sent]);
  });
});
parts.push(async () => {
  const page = open();
  await page.showing();
  page.id('cancel').click();
  check('the page sees the click on Cancel', 1, page.canceled);
});
parts.push(async () => {
  const page = open();
  const shown = page.next(page.ask, 'shown');
  await page.showing();
  page.id('go').click();
  page.beside(page.ask);
  await shown;
  check('a click on the button in the fade-in counts, and one beside the dialog does not close it',
    [1, true], [page.sent, page.isOpen()]);
  const hidden = page.next(page.ask, 'hidden');
  page.beside(page.ask);
  check('a click beside the open dialog closes it', true, await hidden);
});
// Escape before the dialog has the class show: only the backdrop fades then.
parts.push(async () => {
  const page = open();
  page.$('#ask').modal('show');
  const early = !page.isOpen();
  const hidden = page.next(page.ask, 'hidden');
  page.key(page.win.document.body, 'Escape');
  page.id('go').click();
  check('Escape while the backdrop fades in: the dialog closes, and nothing is sent', [true, true, 0], [early, await hidden, page.sent]);
});
parts.push(async () => {
  const page = open();
  page.$('#field').on('keydown', (e) => { page.sent += e.key === 'Enter' ? 1 : 10; });
  await page.show();
  page.key(page.id('field'), 'Enter');
  check('Enter counts in an open dialog', 1, page.sent);
  const hidden = page.next(page.ask, 'hidden');
  page.id('cancel').click();
  const kept = page.key(page.id('field'), 'Enter');
  check('Enter in the fade-out does nothing', [1, false], [page.sent, kept]);
  page.key(page.id('field'), 'Tab');
  check('and another key still works', 11, page.sent);
  await hidden;
});
// The page removes its handlers, or one of them fails: the next opening stays.
parts.push(async () => {
  const page = open();
  await page.showing();
  page.$('#ask').on('shown.bs.modal', () => {});
  const hidden = page.next(page.ask, 'hidden');
  page.id('cancel').click();
  page.id('cancel').click();
  page.$('#ask').off('shown.bs.modal');
  check('the close does not need the jQuery handlers', true, await hidden);
});
for (const [name, close] of [['Cancel', (page) => page.id('cancel').click()], ['$.hideModal()', (page) => page.$.hideModal('#ask')]]) {
  parts.push(async () => {
    const page = open();
    await page.showing();
    close(page);
    // As if the event shown.bs.modal never came.
    const inst = page.win.bootstrap.Modal.getInstance(page.ask);
    inst._isShown = false;
    inst._isTransitioning = false;
    const shown = page.next(page.ask, 'shown');
    page.$('#ask').modal('show');
    await shown;
    page.id('go').click();
    check(name + ': a close that was left over does not close the next opening', [true, 1], [inst._isShown, page.sent]);
  });
}
parts.push(async () => {
  const page = open();
  let busy = true;
  page.$('#ask').on('hide.bs.modal', (e) => { if (busy) { e.preventDefault(); } });
  const shown = page.next(page.ask, 'shown');
  await page.showing();
  page.id('cancel').click();
  await shown;
  page.id('go').click();
  check('a dialog that refuses to close stays open and works', [true, 1], [page.isOpen(), page.sent]);
  busy = false;
  const hidden = page.next(page.ask, 'hidden');
  page.id('cancel').click();
  check('and closes later', true, await hidden);
});
parts.push(async () => {
  const page = open();
  page.$('#ask').modal({ keyboard: false });
  const shown = page.next(page.ask, 'shown');
  await page.showing();
  page.key(page.win.document.body, 'Escape');
  await shown;
  check('Escape does not close a dialog that has it off', true, page.isOpen());
});
parts.push(async () => {
  const page = open();
  const answers = [];
  const box = page.win.bootbox.confirm('Disable it?', (answer) => { answers.push(answer); })[0];
  if (!box.classList.contains('show')) {
    await page.fadesIn(box);
  }
  const hidden = page.next(box, 'hidden');
  const [cancel, ok] = box.querySelectorAll('.modal-footer button');
  cancel.click();
  ok.click();
  check('bootbox: Cancel in the fade-in closes, and OK does not count', [true, [false]], [await hidden, answers]);
});
parts.push(async () => {
  const page = open();
  const answers = [];
  const box = page.win.bootbox.confirm('Disable it?', (answer) => { answers.push(answer); })[0];
  const hidden = page.next(box, 'hidden');
  page.key(page.win.document.body, 'Escape');
  box.querySelectorAll('.modal-footer button')[1].click();
  check('bootbox: Escape in the fade-in closes, and OK does not count', [true, [false]], [await hidden, answers]);
});
Promise.all(parts.map((part) => part())).then(finish, (e) => { console.log('FAIL: ' + e.stack); process.exit(1); });
NODEEOF
