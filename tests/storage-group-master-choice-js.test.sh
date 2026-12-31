#!/bin/bash
#
# The master choice of a storage group is off until its list is there (#4582).
# Without the list the script posted an empty choice, and an empty choice clears
# the master of the group.
#
# Runs the real fog.storagegroup.edit.js in jsdom (tests/lib/fog-page.js), with
# the real $.apiCall() of fog.common.js. Only $.ajax, the lists and the timer of
# the page are made here.
#
# Usage: bash tests/storage-group-master-choice-js.test.sh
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
const { open, check, finish } = require('./tests/lib/fog-page.js');

const load = () => {
  const win = open('<span id="storagenodeselector"></span>'
    + '<button id="storagegroup-storagenode-master-send" method="post" action="?sub=edit"></button>',
  { address: '?node=storagegroup&sub=edit&id=1' });
  const { $ } = win;
  const page = { posts: [], lists: [], shown: 0 };
  const list = { on: () => list, draw: () => list, search: () => list };
  win.Pace.track = (send) => send();
  win.Pace.ignore = (send) => send();
  win.setTimeout = (work) => { work(); return 0; };
  $.notifyFromAPI = () => { page.shown += 1; };
  $.ajax = (url, options) => {
    const request = options || url;
    (request.data && request.data.confirmmaster ? page.posts : page.lists).push(request);
  };
  $.fn.registerTable = () => list;
  $.registerAssociationTab = (options) => {
    if (options.slug === 'storagegroup-storagenode') { page.reload = options.afterCommit; }
    return list;
  };
  win.eval(fs.readFileSync('packages/web/management/js/fog/storagegroup/fog.storagegroup.edit.js', 'utf8'));
  const button = win.document.getElementById('storagegroup-storagenode-master-send');
  page.off = () => button.disabled;
  // The handler itself, as a script that turns the button on would reach it.
  page.press = () => { $(button).triggerHandler('click'); return page.posts.map((post) => post.data); };
  page.answer = (disablebtn) => page.lists[page.lists.length - 1].success({
    content: disablebtn ? 'No storage nodes' : '<select id="storagenode"><option value="">-</option>'
      + '<option value="1" selected>one</option><option value="2">two</option></select>',
    disablebtn,
  });
  page.fail = () => page.lists[page.lists.length - 1].error({ status: 500, responseJSON: { error: 'No' } });
  page.pick = (value) => { win.document.getElementById('storagenode').value = value; };
  return page;
};

let page = load();
check('before the list: off, and a click sends nothing', [true, []], [page.off(), page.press()]);
page.answer(false);
check('with the list: on', false, page.off());
page.pick('2');
check('it sends the choice', [{ confirmmaster: 1, master: '2' }], page.press());

page = load();
page.answer(false);
page.pick('');
check('the blank choice is sent', [{ confirmmaster: 1, master: '' }], page.press());
page.reload();
check('while the list loads again: off', true, page.off());
page.posts[0].success({ msg: 'Done' });
check('the answer of a save does not turn it on', true, page.off());

page = load();
if (page.lists[0].error) { page.fail(); }
check('after a failed list: off, one message, nothing sent', [true, 1, []], [page.off(), page.shown, page.press()]);

page = load();
page.answer(true);
check('a group with no nodes: off', [true, []], [page.off(), page.press()]);
finish();
NODEEOF
