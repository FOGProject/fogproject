#!/bin/sh
#
# The Dashboard card "Needs attention", in the browser (#4370).
#
# THE RULE. The card asks for its lines when the page opens, then every minute,
# and for the storage nodes every five minutes. It draws one list from both
# answers, in a fixed order, and touches the page only when that list changes.
# A failed request keeps the lines and says so. A hidden tab asks nothing, and
# asks when it is visible again. Nothing goes on after the card is gone.
#
# This EXECUTES fog.common.js and fog.dashboard.js on a real DOM (jsdom), with
# the real jQuery and the card that PHP draws. The network and the long timers
# are replaced: a request waits until the test answers it, and a timer until
# the test runs it. The other cards are not on the page.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node, php or jsdom missing the test FAILS if CI is
# set, and prints SKIP otherwise.
#
# Usage: sh tests/dashboard-attention.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u

ROOT="$(cd "$(dirname "$0")/.." && pwd)"

missing() {
    if [ -n "${CI:-}" ]; then
        echo "FAIL: $1"
        exit 1
    fi
    echo "SKIP: $1"
    exit 0
}

command -v node >/dev/null 2>&1 || missing "node is not installed"
command -v php >/dev/null 2>&1 || missing "php is not installed"

WORK="$(mktemp -d)" || exit 1
trap 'rm -rf "$WORK"' EXIT

FOG_TEST_ROOT="$ROOT" php >"$WORK/card.html" 2>"$WORK/errors" <<'PHPEOF'
<?php
require_once getenv('FOG_TEST_ROOT') . '/tests/lib/fog-test-harness.php';
FogTestHarness::boot('dashboard-attention-js');
FogTestHarness::fakeDb();
echo \FOG\Pages\DashboardPage::attentionCard([]);
PHPEOF

grep -q 'dashboard-attention' "$WORK/card.html" || {
    echo "FAIL: DashboardPage drew no card"
    cat "$WORK/errors"
    exit 1
}

cat >"$WORK/test.js" <<'NODEEOF'
'use strict';
const fs = require('fs');
const path = require('path');
const [ROOT, CARD] = process.argv.slice(2);
const page = require(path.join(ROOT, 'tests/lib/fog-page.js'));
const card = fs.readFileSync(CARD, 'utf8');
const script = fs.readFileSync(
  path.join(ROOT, 'packages/web/management/js/fog/dashboard/fog.dashboard.js'), 'utf8');
const MINUTE = 60000;
const check = page.check;
const pause = () => new Promise(done => setTimeout(done, 5));

async function open(options = {}) {
  const win = page.open('<div id="ajaxPageWrapper">' + card + '</div>', {address: '?node=home'});
  const $ = win.jQuery;
  const sent = [];
  const timers = [];
  let hidden = !!options.hidden;
  Object.defineProperty(win.document, 'hidden', {get: () => hidden, configurable: true});
  win.Pace = {ignore: fn => fn(), track: fn => fn()};
  win.Chart = {defaults: {animation: {}}};
  $.fogLoadNotices = () => {};
  $.fogOverview = {IMAGING_KIND_COLORS: {}};
  $.fn.select2 = function() { return this; };
  $.ajax = request => {
    const sub = (/sub=(\w+)/.exec(request.url) || [])[1];
    // The other widgets ask too. Their cards are not on this page.
    if (!/^attention/.test(sub)) {
      return {};
    }
    const entry = {
      sub, type: request.type || request.method || 'get', open: true,
      answer: body => {
        entry.open = false;
        request.success(JSON.parse(JSON.stringify(body)));
        request.complete();
      },
      fail: () => {
        entry.open = false;
        request.error({status: 500}, 'error', '');
        request.complete();
      }
    };
    sent.push(entry);
    return {};
  };
  win.setTimeout = (fn, ms) => {
    // jQuery's own next tick stays real.
    if (!ms || ms < 1000) {
      return setTimeout(fn, ms || 0);
    }
    timers.push({fn, ms});
    return timers.length;
  };
  win.eval(script);
  // The script starts its widgets on page ready, before this callback.
  await new Promise(done => $(done));
  const el = win.document.getElementById('dashboard-attention');
  let changes = 0;
  const observer = new win.MutationObserver(list => { changes += list.length; });
  observer.observe(el.closest('.card'), {childList: true, subtree: true, attributes: true, characterData: true});
  const last = sub => sent.filter(entry => entry.sub === sub).pop();
  return {
    win, $, el, timers,
    asked: sub => sent.filter(entry => entry.sub === sub).length,
    type: sub => last(sub).type,
    // Answers the open request of a sub, or fails it with null.
    answer: async (sub, body) => {
      const entry = last(sub);
      if (!entry.open) {
        throw new Error('no open request of ' + sub);
      }
      if (body === null) {
        entry.fail();
      } else {
        entry.answer(body);
      }
      await pause();
    },
    // Runs the timers that wait, as if their time was over.
    tick: async () => {
      timers.splice(0).forEach(timer => timer.fn());
      await pause();
    },
    show: async visible => {
      hidden = !visible;
      win.document.dispatchEvent(new win.Event('visibilitychange'));
      await pause();
    },
    changes: () => { const n = changes; changes = 0; return n; },
    lines: () => $('#dashboard-attention > li').map((i, li) => $(li).text().trim()).get(),
    links: () => $('#dashboard-attention a').map((i, a) => $(a).attr('href')).get(),
    loading: () => $(el).closest('.card').children('.overlay').length
  };
}

const item = (key, count, text) => ({key, count, text: text || count + ' ' + key, url: '?node=' + key});
const NONE = ['Nothing needs attention'];
const FAULT = 'Some checks gave no answer.';

(async () => {
  // ------------------------------------------------------------ the first draw
  let p = await open();
  check('it asks for both when the page opens', [1, 1], [p.asked('attention'), p.asked('attentionnodes')]);
  check('with GET', ['get', 'get'], [p.type('attention'), p.type('attentionnodes')]);
  check('the card loads until an answer comes', [1, []], [p.loading(), p.lines()]);
  await p.answer('attention', {items: [item('tasks', 1), item('disks', 2)]});
  check('the first answer is drawn, the nodes are not waited for', ['1 tasks', '2 disks'], p.lines());
  check('the card loads no more', 0, p.loading());
  await p.answer('attentionnodes', {items: [item('nodes', 3)]});
  check('the nodes go to their place in the order', ['1 tasks', '3 nodes', '2 disks'], p.lines());
  check('each line is one link', ['?node=tasks', '?node=nodes', '?node=disks'], p.links());
  check('with one icon', 3, p.$('#dashboard-attention a > i').length);
  check('the list is a live region', 'polite', p.el.getAttribute('aria-live'));

  // ------------------------------------------------------ the polls, the change
  check('the counts wait a minute', true, p.timers.some(timer => timer.ms === MINUTE));
  check('the nodes wait up to five minutes', true,
    p.timers.some(timer => timer.ms > MINUTE && timer.ms <= 5 * MINUTE));
  p.$('#dashboard-attention a').get(1).focus();
  const focused = p.win.document.activeElement;
  p.changes();
  await p.tick();
  check('it asks again', [2, 2], [p.asked('attention'), p.asked('attentionnodes')]);
  await p.answer('attention', {items: [item('tasks', 1), item('disks', 2)]});
  await p.answer('attentionnodes', {items: [item('nodes', 3)]});
  check('the same answer touches nothing', 0, p.changes());
  check('and the focus stays on the link', true, focused === p.win.document.activeElement && focused.tagName === 'A');
  await p.tick();
  await p.answer('attention', {items: [item('disks', 2)]});
  check('a changed answer is drawn', ['3 nodes', '2 disks'], p.lines());
  await p.answer('attentionnodes', {items: []});
  check('and the nodes that answer again are gone', ['2 disks'], p.lines());
  await p.tick();
  await p.answer('attention', {items: []});
  check('no item in both answers', NONE, p.lines());

  // -------------------------------------------------------------- no answer yet
  p = await open();
  await p.answer('attention', {items: []});
  check('one empty answer does not say that all is well', [1, []], [p.loading(), p.lines()]);
  await p.answer('attentionnodes', {items: []});
  check('two do', [0, NONE], [p.loading(), p.lines()]);

  p = await open();
  await p.answer('attention', {items: [item('disks', 2)]});
  await p.tick();
  await p.answer('attention', {items: []});
  check('a line that is gone does not wait for the nodes', [1, []], [p.loading(), p.lines()]);
  await p.answer('attentionnodes', {items: []});
  check('and then nothing needs attention', [0, NONE], [p.loading(), p.lines()]);

  // ------------------------------------------------------------------ the fault
  p = await open();
  await p.answer('attention', {items: [item('tasks', 1), item('images', 4)]});
  await p.answer('attentionnodes', {items: []});
  await p.tick();
  await p.answer('attention', null);
  check('a failed request keeps the lines and says so', ['1 tasks', '4 images', FAULT], p.lines());
  check('the added line is muted', true, p.$('#dashboard-attention > li').last().hasClass('text-muted'));
  await p.answer('attentionnodes', {items: []});
  check('a good answer of the nodes does not clear it', ['1 tasks', '4 images', FAULT], p.lines());
  await p.tick();
  await p.answer('attention', {items: [item('tasks', 1), {key: 'images', count: null}]});
  check('a count that is null keeps its last line', ['1 tasks', '4 images', FAULT], p.lines());
  await p.tick();
  await p.answer('attention', {items: [item('tasks', 1)]});
  check('the next good answer clears it', ['1 tasks'], p.lines());
  await p.tick();
  await p.answer('attention', {error: 'You are not signed in'});
  check('an answer without items is a failed one', ['1 tasks', FAULT], p.lines());

  p = await open();
  await p.answer('attention', {items: [{key: 'tasks', count: null}]});
  await p.answer('attentionnodes', {items: []});
  check('with no line it never says that nothing needs attention', [FAULT], p.lines());
  await p.tick();
  await p.answer('attention', {items: []});
  check('until each check answered', NONE, p.lines());
  await p.answer('attentionnodes', {items: [item('nodes', 5)], partial: true});
  check('a partial answer says so', ['5 nodes', FAULT], p.lines());

  // ------------------------------------------------------------ text, not HTML
  p = await open();
  await p.answer('attention', {items: [item('tasks', 1, '<b id="bad">x</b>')]});
  check('the text goes in as text', [0, ['<b id="bad">x</b>']], [p.$('#bad').length, p.lines()]);

  // ------------------------------------------------------------ the hidden tab
  p = await open({hidden: true});
  check('a page that opens hidden asks nothing', [0, 0], [p.asked('attention'), p.asked('attentionnodes')]);
  await p.show(true);
  check('it asks when it is visible', [1, 1], [p.asked('attention'), p.asked('attentionnodes')]);
  await p.show(false);
  await p.show(true);
  check('a request on its way is not sent twice', [1, 1], [p.asked('attention'), p.asked('attentionnodes')]);
  await p.answer('attention', {items: []});
  await p.answer('attentionnodes', {items: []});
  await p.show(false);
  await p.tick();
  check('a hidden tab skips the request', [1, 1], [p.asked('attention'), p.asked('attentionnodes')]);
  check('and sets no timer', 0, p.timers.length);
  await p.show(true);
  check('and asks at once when it is visible again', [2, 2], [p.asked('attention'), p.asked('attentionnodes')]);
  await p.answer('attention', {items: []});
  await p.answer('attentionnodes', {items: []});
  check('one timer for each chain', 2, p.timers.length);

  // ---------------------------------------------------------- the card is gone
  // Hidden, then another page: the skipped requests must not come back.
  await p.show(false);
  await p.tick();
  let listening = 0;
  const remove = p.win.document.removeEventListener.bind(p.win.document);
  p.win.document.removeEventListener = (name, fn) => {
    listening += name === 'visibilitychange' ? 1 : 0;
    remove(name, fn);
  };
  p.$('#ajaxPageWrapper').html('<p>Hosts</p>');
  await p.show(true);
  check('after the card is gone, visibilitychange asks nothing', [2, 2],
    [p.asked('attention'), p.asked('attentionnodes')]);
  check('and the listener is removed', 1, listening);

  p = await open();
  await p.answer('attention', {items: []});
  await p.answer('attentionnodes', {items: []});
  p.$('#ajaxPageWrapper').html('<p>Hosts</p>');
  await p.tick();
  check('the polls end with the card', [1, 1, 0],
    [p.asked('attention'), p.asked('attentionnodes'), p.timers.length]);

  // Back on the Dashboard before the old timers ran: only the new card asks.
  p = await open();
  await p.answer('attention', {items: []});
  await p.answer('attentionnodes', {items: []});
  p.$('#ajaxPageWrapper').html(card);
  await p.tick();
  check('an old poll does not serve the card of a later visit', [1, 1],
    [p.asked('attention'), p.asked('attentionnodes')]);
  page.finish();
})().catch(error => {
  console.log('FAIL: ' + error.stack);
  process.exit(1);
});
NODEEOF

node "$WORK/test.js" "$ROOT" "$WORK/card.html"
