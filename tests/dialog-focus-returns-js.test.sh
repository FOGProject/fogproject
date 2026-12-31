#!/bin/bash
#
# After a dialog that a menu item opened, the focus is on the button that opens
# the menu (#4552).
#
# Runs the real fog.common.js and bootstrap-jquery-shim.js on the real Bootstrap
# and bootbox in jsdom (tests/lib/fog-page.js). The menu has the markup of
# FOGPage::makeActionGroup(). Each focus is read 300 ms after hidden.bs.modal.
#
# Usage: bash tests/dialog-focus-returns-js.test.sh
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
const wait = (ms) => new Promise((done) => setTimeout(done, ms));

const dialog = (id, fade) => '<div class="modal' + fade + '" id="' + id + '" tabindex="-1" style="display: none;">'
  + '<div class="modal-dialog"><div class="modal-content"><input class="field">'
  + '<button type="button" class="cancel" data-bs-dismiss="modal">Cancel</button></div></div></div>';

// A list page. fade: the class of its dialogs.
const open = (fade = ' fade') => {
  const win = fog.open('<style>.fade, .modal-dialog { transition-duration: 0.2s; transition-delay: 0s; }</style>'
    + '<input id="field"><button id="plain">Plain</button>'
    + '<div id="parent"><div class="btn-group" id="group"><button type="button" id="main">Edit</button>'
    + '<button type="button" id="arrow" class="dropdown-toggle dropdown-toggle-split" data-bs-toggle="dropdown"></button>'
    + '<ul class="dropdown-menu" role="menu"><li><button type="button" class="dropdown-item" id="item">More</button></li></ul>'
    + '</div></div>'
    + '<div class="btn-group" id="columns"><button type="button">Columns</button>'
    + '<div class="dt-button-collection"><button type="button" class="dropdown-item" id="column">Name</button></div></div>'
    + dialog('one', fade) + dialog('two', fade));
  ['bootstrap5.bundle.min.js', 'bootbox.min.js', 'fog/bootstrap-jquery-shim.js'].forEach(
    (file) => win.eval(fs.readFileSync(js + file, 'utf8')));
  const { $, document } = win;
  const id = (name) => document.getElementById(name);
  const page = { win, $, id, errors: [], focused: [] };
  win.addEventListener('error', (e) => page.errors.push(String(e.message)));
  // A dialog that never opens or closes is a broken test.
  page.next = (el, event) => new Promise((done, fail) => {
    const late = setTimeout(() => fail(new Error(el.id + ': no ' + event)), 10000);
    el.addEventListener(event + '.bs.modal', () => { clearTimeout(late); done(); }, { once: true });
  });
  // jsdom does not move the focus on click().
  page.click = (name) => { id(name).focus(); id(name).click(); };
  page.show = (name) => $(id(name)).modal('show');
  page.opens = async (name, run) => { const shown = page.next(id(name), 'shown'); run(); await shown; };
  page.escape = (name) => id(name).dispatchEvent(
    new win.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
  page.cancel = (name) => id(name).querySelector('.cancel').click();
  page.closes = async (name, how = page.escape) => {
    const hidden = page.next(id(name), 'hidden');
    how(name);
    await hidden;
  };
  page.focus = async () => {
    await wait(300);
    const active = document.activeElement;
    return active.id || active.className || active.tagName;
  };
  // Notes each focus on a button of the group until it is called.
  page.watch = () => {
    const note = (e) => page.focused.push(e.target.id);
    ['main', 'arrow'].forEach((name) => id(name).addEventListener('focus', note));
    return () => {
      ['main', 'arrow'].forEach((name) => id(name).removeEventListener('focus', note));
      return page.focused;
    };
  };
  // The menu item opens the first dialog.
  page.fromMenu = async () => {
    $('#item').on('click', () => page.show('one'));
    await page.opens('one', () => page.click('item'));
  };
  return page;
};

const parts = {
  'Escape': async (name) => {
    const page = open();
    await page.fromMenu();
    await page.closes('one');
    check(name + ': the focus is on the arrow', 'arrow', await page.focus());
  },
  'Cancel': async (name) => {
    const page = open();
    await page.fromMenu();
    await page.closes('one', page.cancel);
    check(name + ': the focus is on the arrow', 'arrow', await page.focus());
  },
  'no fade': async (name) => {
    for (const how of ['escape', 'cancel']) {
      const page = open('');
      await page.fromMenu();
      await page.closes('one', page[how]);
      check(name + ', ' + how + ': the focus is on the arrow', 'arrow', await page.focus());
    }
  },
  'a dialog 200 ms after the click': async (name) => {
    const page = open();
    page.$('#item').on('click', () => setTimeout(() => page.show('one'), 200));
    await page.opens('one', () => page.click('item'));
    await page.closes('one');
    check(name + ': the focus is on the arrow', 'arrow', await page.focus());
  },
  // bootbox removes its dialog before hidden.bs.modal is at the document.
  'a bootbox dialog': async (name) => {
    const page = open();
    let box;
    page.$('#item').on('click', () => { box = page.win.bootbox.confirm('Sure?', () => {})[0]; });
    page.click('item');
    await page.next(box, 'shown');
    const hidden = page.next(box, 'hidden');
    page.$(box).modal('hide');
    await hidden;
    check(name + ': the focus is on the arrow', ['arrow', false],
      [await page.focus(), page.win.document.contains(box)]);
  },
  'the arrow is off': async (name) => {
    const off = {
      'disabled': [(page) => { page.id('arrow').disabled = true; }, ['main']],
      'd-none': [(page) => page.id('arrow').classList.add('d-none'), ['main']],
      'hidden': [(page) => { page.id('arrow').hidden = true; }, ['main']],
      'display: none': [(page) => { page.id('arrow').style.display = 'none'; }, ['main']],
      'every button disabled': [(page) => page.$('#group button').prop('disabled', true), []],
      'a d-none parent': [(page) => page.id('parent').classList.add('d-none'), []],
    };
    await Promise.all(Object.keys(off).map(async (how) => {
      const page = open();
      await page.fromMenu();
      off[how][0](page);
      const focused = page.watch();
      await page.closes('one');
      await page.focus();
      check(name + ' (' + how + '): what got the focus, and the errors', [off[how][1], []], [focused(), page.errors]);
    }));
  },
  // The list turns its buttons on again after the dialog.
  'the arrow is on again 100 ms after the close': async (name) => {
    const page = open();
    await page.fromMenu();
    page.id('arrow').disabled = true;
    await page.closes('one');
    setTimeout(() => { page.id('arrow').disabled = false; }, 100);
    check(name + ': the focus is on the arrow', 'arrow', await page.focus());
  },
  'a second dialog on top of the first': async (name) => {
    const page = open();
    await page.fromMenu();
    const focused = page.watch();
    await page.opens('two', () => page.show('two'));
    await page.closes('two');
    await page.focus();
    check(name + ': no focus on the group before both are closed', [], focused());
    await page.closes('one');
    check(name + ': then the focus is on the arrow', 'arrow', await page.focus());
  },
  'the first dialog closes under the second': async (name) => {
    // Without a fade the first one is gone before the second has the class show.
    for (const fade of [' fade', '']) {
      const page = open(fade);
      page.id('two').classList.add('fade');
      await page.fromMenu();
      const focused = page.watch();
      const shown = page.next(page.id('two'), 'shown');
      page.show('two');
      await page.closes('one', () => page.$('#one').modal('hide'));
      await shown;
      await page.focus();
      check(name + (fade ? '' : ', no fade') + ': no focus on the group while the second is open', [], focused());
      await page.closes('two');
      check(name + (fade ? '' : ', no fade') + ': then the focus is on the arrow', 'arrow', await page.focus());
    }
  },
  "the second opens from the first one's hidden.bs.modal": async (name) => {
    for (const second of ['two', 'one']) {
      const page = open();
      await page.fromMenu();
      const focused = page.watch();
      const shown = page.next(page.id(second), 'shown');
      page.$('#one').one('hidden.bs.modal', () => page.show(second));
      await page.closes('one');
      await shown;
      await page.focus();
      check(name + ' (' + second + '): no focus on the group while it is open', [], focused());
      await page.closes(second);
      check(name + ' (' + second + '): then the focus is on the arrow', 'arrow', await page.focus());
    }
  },
  'the second opens after the first one removed itself': async (name) => {
    const page = open();
    await page.fromMenu();
    const focused = page.watch();
    const shown = page.next(page.id('two'), 'shown');
    page.$('#one').on('hidden.bs.modal', (e) => { e.target.remove(); page.show('two'); });
    await page.closes('one');
    await shown;
    await page.focus();
    check(name + ': no focus on the group while it is open', [], focused());
    await page.closes('two');
    check(name + ': then the focus is on the arrow', 'arrow', await page.focus());
  },
  'a page that sets the focus in hidden.bs.modal': async (name) => {
    const page = open();
    await page.fromMenu();
    page.$('#one').on('hidden.bs.modal', () => page.id('field').focus());
    await page.closes('one');
    check(name + ': the focus stays there', 'field', await page.focus());
  },
  'a dialog of another button after a menu item': async (name) => {
    for (const button of ['plain', 'column']) {
      const page = open();
      const focused = page.watch();
      page.click('item');
      page.$(page.id(button)).on('click', () => page.show('one'));
      await page.opens('one', () => page.click(button));
      await page.closes('one');
      await page.focus();
      check(name + ' (' + button + '): the focus does not go to the menu', [], focused());
    }
  },
  'a dialog of another button after a dialog of the menu': async (name) => {
    const page = open();
    await page.fromMenu();
    await page.closes('one');
    await page.focus();
    const focused = page.watch();
    page.$('#plain').on('click', () => page.show('one'));
    await page.opens('one', () => page.click('plain'));
    await page.closes('one');
    await page.focus();
    check(name + ': the focus does not go to the menu', [], focused());
  },
  'a dialog that opens by itself after a dialog of the menu': async (name) => {
    const page = open();
    await page.fromMenu();
    await page.closes('one');
    await page.focus();
    const focused = page.watch();
    await page.opens('two', () => page.show('two'));
    await page.closes('two');
    await page.focus();
    check(name + ': the focus does not go to the menu', [], focused());
  },
  'a dialog of another button after an open dialog was removed': async (name) => {
    const page = open();
    await page.fromMenu();
    page.$('#one').remove();
    const focused = page.watch();
    page.$('#plain').on('click', () => page.show('two'));
    await page.opens('two', () => page.click('plain'));
    await page.closes('two');
    await page.focus();
    check(name + ': the focus does not go to the menu', [], focused());
  },
  'another button opens and closes a dialog right after the close': async (name) => {
    const page = open('');
    await page.fromMenu();
    const focused = page.watch();
    page.$('#plain').on('click', () => page.show('two'));
    await page.closes('one');
    // Both in one step, so they are inside the 150 ms.
    page.click('plain');
    page.escape('two');
    check(name + ': it is closed', false, page.id('two').classList.contains('show'));
    await page.focus();
    check(name + ': the focus does not go to the menu', [], focused());
  },
};

// A part that throws is a failure, and the others still run.
(async () => {
  await Promise.all(Object.keys(parts).map(
    (name) => parts[name](name).catch((e) => check(name + ' runs', 'no error', String(e)))));
  finish();
})();
NODEEOF
