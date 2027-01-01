#!/bin/sh
#
# The notices above every page (#3974), in the browser.
#
# THE RULE. A full page load asks for the notices once. The Dashboard asks with
# fresh=1, in place of that request. A link to another page asks for nothing
# and leaves the notices as they are. A notice goes away only after the user's
# choice is stored. A saved setting, or a change of a plugin, asks again with
# fresh=1: it can be what the notice asks for.
#
# This EXECUTES fog.common.js and fog.notices.js on a real DOM (jsdom), with
# the real jQuery and Bootstrap. Only the network is replaced: each request
# waits until the test answers it.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node or jsdom missing the test FAILS if CI is set, and
# prints SKIP otherwise.
#
# Usage: sh tests/notices-bar.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u

ROOT="$(cd "$(dirname "$0")/.." && pwd)"

if [ ! -f "$ROOT/packages/web/management/js/fog/fog.notices.js" ]; then
    echo "FAIL: js/fog/fog.notices.js does not exist"
    exit 1
fi
if ! command -v node >/dev/null 2>&1; then
    if [ -n "${CI:-}" ]; then
        echo "FAIL: node is not installed"
        exit 1
    fi
    echo "SKIP: node is not installed"
    exit 0
fi

node - "$ROOT" <<'NODEEOF'
const fs = require('fs');
const path = require('path');
const ROOT = process.argv[2];
const WEB = path.join(ROOT, 'packages/web/management');

const jsdom = require(ROOT + '/tests/lib/find-jsdom.js')(ROOT);
if (!jsdom) {
  console.log((process.env.CI ? 'FAIL' : 'SKIP') + ': jsdom is not installed');
  process.exit(process.env.CI ? 1 : 0);
}

let failures = 0;
function check(name, cond, got) {
  console.log((cond ? 'ok  ' : 'FAIL: ') + name + (cond || got === undefined ? '' : ' (got ' + got + ')'));
  failures += cond ? 0 : 1;
}
const src = function(rel) { return fs.readFileSync(path.join(WEB, 'js', rel), 'utf8'); };
const pause = function(ms) { return new Promise(function(done) { setTimeout(done, ms); }); };

// The container as the page shell writes it, with its texts.
const shell = fs.readFileSync(path.join(WEB, 'other/index.php'), 'utf8');
const container = ((shell.match(/<div id="fog-notices"[\s\S]*?><\/div>/) || [''])[0])
  .replace(/<\?=[^']*'([^']*)'[^?]*\?>/g, '$1');
// The line of the Dashboard's own script that asks for the notices.
const dashboard = (src('fog/dashboard/fog.dashboard.js').match(/^\s*\$\.fogLoadNotices\(.*\);$/m) || [''])[0];

// jQuery runs the ready functions in order, so this one is after those of the
// page. A fixed time is too short on a machine that is busy.
const ready = async function(win) {
  await new Promise(function(done) { win.jQuery(done); });
  await pause(30);
};
// Waits until there is a result, 5 seconds at most.
const until = async function(found) {
  for (let i = 0; i < 100 && !found(); i++) {
    await pause(50);
  }
};
const NETWORK = `
  window.sent = [];
  jQuery.ajaxTransport('+*', function(options) {
    return {
      send: function(headers, complete) {
        window.sent.push({
          url: options.url, type: options.type, data: options.data, aborted: false,
          answer: function(status, body, head) { complete(status, '', {text: body}, head || ''); }
        });
        this.at = window.sent.length - 1;
      },
      abort: function() { window.sent[this.at].aborted = true; }
    };
  });`;

async function open(opts) {
  const errors = [];
  const quiet = new jsdom.VirtualConsole();
  quiet.on('jsdomError', function(e) { errors.push(e.message); });
  const win = new jsdom.JSDOM('<!doctype html><html><body>'
    + '<ul class="sidebar-menu"><li class="nav-item">'
    + '<a class="nav-link ajax-page-link" href="?node=image">Images</a></li></ul>'
    + (opts.signedOut ? '' : container)
    + '<div id="ajaxPageWrapper"><p>Hosts</p></div></body></html>', {
    runScripts: 'outside-only',
    pretendToBeVisual: true,
    virtualConsole: quiet,
    url: 'https://fog.example/fog/management/index.php?node=host&sub=list'
  }).window;
  win.scrollTo = function() {};
  win.eval('window.Pace = {track: function(fn) { fn(); }, ignore: function(fn) { fn(); }};');
  win.eval(src('jquery.min.js'));
  win.eval(NETWORK);
  win.eval(src('bootstrap5.bundle.min.js'));
  win.eval(src('fog/fog.common.js'));
  win.eval(src('fog/fog.notices.js'));
  if (opts.dashboard) {
    win.eval(dashboard);
  }
  await ready(win);
  const $ = win.jQuery;
  return {
    win: win,
    $: $,
    errors: errors,
    asked: function() { return win.sent.filter(function(r) { return /sub=notices/.test(r.url); }); },
    stored: function() { return win.sent.filter(function(r) { return /system\/userpref\/notice/.test(r.url); }); },
    titles: function() { return $('#fog-notices h4').map(function() { return $(this).text(); }).get().join('|'); },
    more: function() { return $('#fog-notices .btn-outline-secondary'); },
    item: function(at, label) {
      return $('#fog-notices .callout').eq(at).find('.dropdown-item').filter(function() {
        return $(this).text() === label;
      });
    },
    toasts: function() { return $('.fog-toast').text(); }
  };
}

const notice = function(key, level, extra) {
  return Object.assign({key: key, stamp: 's-' + key, level: level, title: 'T ' + key, text: 'B ' + key, link: null}, extra);
};
const three = [
  notice('stored-key', 'danger'),
  notice('plugin-update', 'warning', {link: {url: '?node=plugin', text: 'Open Plugins'}}),
  notice('plugin.demo.x', 'warning', {title: '<script>window.bad = 1</script><b>x</b>'})
];
// The clock of the server is one hour ahead of the browser's.
const answer = function(request, notices) {
  const now = Math.floor(Date.now() / 1000) + 3600;
  request.answer(200, JSON.stringify({now: now, notices: notices}), 'Content-Type: application/json');
  return now;
};

(async function() {
  check('the page shell has the container, with its texts', /data-week="Hide for a week"/.test(container), container);
  check('the Dashboard asks for fresh notices', '$.fogLoadNotices(true);' === dashboard.trim(), dashboard);

  // -------------------------------------------------------- which page asks
  let page = await open({signedOut: true});
  check('no container: no request', 0 === page.asked().length);

  page = await open({dashboard: true});
  check('the Dashboard asks once, with fresh=1',
    1 === page.asked().length && /&fresh=1$/.test(page.asked()[0].url),
    JSON.stringify(page.asked()));

  page = await open({});
  check('a full page load asks once, without fresh',
    1 === page.asked().length && !/fresh/.test(page.asked()[0].url),
    JSON.stringify(page.asked()));
  check('nothing shows before the answer', '' === page.$('#fog-notices').html().trim());

  // -------------------------------------------------- a link to another page
  page.$('.ajax-page-link').trigger('click');
  check('a link does not abort the request for the notices', !page.asked()[0].aborted);
  let now = answer(page.asked()[0], three);
  const link = page.win.sent.filter(function(r) { return /node=image/.test(r.url); })[0];
  link.answer(200, '<p>Images</p>', [
    'Content-Type: text/html', 'X-FOG-Stylesheets: []', 'X-FOG-JavaScripts: []', 'X-FOG-Common-JavaScripts: []'
  ].join('\r\n'));
  await pause(30);
  check('the page content is the other page', 'Images' === page.$('#ajaxPageWrapper').text(), page.$('#ajaxPageWrapper').text());
  check('the notices are still there, and nothing asked again',
    'T stored-key' === page.titles() && 1 === page.asked().length, page.titles());

  // ------------------------------------------------------- more than one
  check('one notice is open, the others wait behind "2 more"', '2 more' === page.more().text(), page.more().text());
  page.more().trigger('click');
  check('the button opens the others, in order',
    'T stored-key|T plugin-update|<script>window.bad = 1</script><b>x</b>' === page.titles(), page.titles());
  check('and goes away', 0 === page.more().length);
  check('a title with markup is text', 0 === page.$('#fog-notices script, #fog-notices h4 b').length && !page.win.bad);
  check('the link goes to its page', '?node=plugin' === page.$('#fog-notices a').attr('href')
    && 'Open Plugins' === page.$('#fog-notices a').text() && 1 === page.$('#fog-notices a').length);
  check('the level colors the notice', page.$('#fog-notices .callout').eq(0).is('.callout-danger')
    && page.$('#fog-notices .callout').eq(1).is('.callout-warning'));

  // --------------------------------------------------------------- the names
  const shape = function() {
    return page.$('#fog-notices .flex-grow-1').children().map(function() { return this.tagName; }).get().join(' ');
  };
  const show = async function(extra) {
    page = await open({});
    answer(page.asked()[0], [notice('two-masters', 'warning', extra)]);
  };
  const list = {url: '?node=storagegroup&sub=list', text: 'Open Storage Groups'};
  const group = function(text, id) { return {text: text, url: '?node=storagegroup&sub=edit&id=' + id}; };
  const nameLinks = function() { return page.$('#fog-notices .flex-grow-1 > div > a'); };
  const hrefs = function() { return nameLinks().map(function() { return page.$(this).attr('href'); }).get().join(' '); };
  const line = function() { return page.$('#fog-notices .flex-grow-1 > div').text(); };

  await show({link: list});
  check('a notice with no field for names has the title, the text and the link', 'H4 SPAN A' === shape(), shape());
  await show({link: list, names: [], more: ''});
  check('so has one with an empty list', 'H4 SPAN A' === shape(), shape());

  await show({names: [group('lab', 4)], more: ''});
  check('one name is a line between the title and the text', 'H4 DIV SPAN' === shape() && 'lab' === line(), shape() + ': ' + line());
  check('it is a bold link to its page', 1 === nameLinks().length && nameLinks().is('.callout-link.fw-bold')
    && '?node=storagegroup&sub=edit&id=4' === hrefs(), hrefs());

  await show({link: list, names: [group('lab', 4), group('office', 5)], more: ''});
  check('two names have a comma between them, and the link stays at the end',
    'H4 DIV SPAN A' === shape() && 'lab, office' === line(), shape() + ': ' + line());
  check('each goes to its own page', '?node=storagegroup&sub=edit&id=4 ?node=storagegroup&sub=edit&id=5' === hrefs(), hrefs());
  check('and each is bold', 2 === nameLinks().filter('.callout-link.fw-bold').length);

  await show({link: list, names: ['a', 'b', 'c', 'd', 'e'].map(group), more: 'and 2 more'});
  check('the text after the names comes last, with a space', 'a, b, c, d, e and 2 more' === line() && 5 === nameLinks().length, line());

  const markup = '<b>x</b><script>window.bad = 1</script>';
  await show({names: [group(markup, 1)], more: '<i>y</i>'});
  check('a name with markup shows as it was typed', markup === nameLinks().text() && markup + ' <i>y</i>' === line(), line());
  check('and makes no element', 0 === page.$('#fog-notices').find('b, i, script').length && !page.win.bad);

  // -------------------------------------------------------------- hiding
  page = await open({});
  now = answer(page.asked()[0], three);
  page.more().trigger('click');
  const close = page.$('#fog-notices .btn-close').eq(0);
  close[0].click();
  check('the close button opens a menu, and hides nothing',
    close.siblings('.dropdown-menu').is('.show') && 3 === page.$('#fog-notices .callout').length);
  check('the menu has the two choices',
    'Hide for a week|Hide permanently' === close.siblings('.dropdown-menu').children().map(function() {
      return page.$(this).text();
    }).get().join('|'));

  page.item(0, 'Hide for a week').trigger('click');
  let store = page.stored()[0];
  check('a week is stored under the key of the notice',
    1 === page.stored().length && 'POST' === store.type && /system\/userpref\/notice\.stored-key$/.test(store.url), store && store.url);
  let value = JSON.parse(JSON.parse(store.data).value);
  check('with the stamp, and a week by the clock of the server',
    's-stored-key' === value.stamp && Math.abs(value.until - now - 604800) <= 2, JSON.stringify(value));
  check('the notice stays until the choice is stored', /T stored-key/.test(page.titles()));
  store.answer(200, '{}', 'Content-Type: application/json');
  check('then it goes', !/T stored-key/.test(page.titles()) && 2 === page.$('#fog-notices .callout').length, page.titles());
  check('with no message for a week', '' === page.toasts(), page.toasts());

  page.item(0, 'Hide permanently').trigger('click');
  store = page.stored()[1];
  check('a permanent choice has no end', null === JSON.parse(JSON.parse(store.data).value).until);
  store.answer(500, '{"error":"The save failed","title":"Error"}', 'Content-Type: application/json');
  check('a store that fails keeps the notice', /T plugin-update/.test(page.titles()), page.titles());
  check('and says so', /The save failed/.test(page.toasts()), page.toasts());
  page.item(0, 'Hide permanently').trigger('click');
  page.stored()[2].answer(200, '{}', 'Content-Type: application/json');
  check('a permanent choice hides the notice', !/T plugin-update/.test(page.titles()), page.titles());
  check('and says where to show it again', /You can show it again under Preferences\./.test(page.toasts()), page.toasts());

  // ------------------------------------------- the save that a notice asks for
  page = await open({});
  answer(page.asked()[0], [three[0]]);
  page.$('#ajaxPageWrapper').html('<input type="search" id="settings-search"><div id="settings-content">'
    + '<div class="settings-row"><input class="form-control" type="text" id="DAYS" name="960" value="0"></div></div>');
  page.win.eval('Common.node = "about"; Common.sub = "settings"; window.$_GET = {};');
  page.win.eval('jQuery.fn.slider = function() { return this; };');
  page.win.eval(src('fog/fog.conditional.fields.js'));
  page.win.eval(src('fog/about/fog.about.settings.js'));
  await ready(page.win);
  const saves = function() {
    return page.win.sent.filter(function(r) { return /node=about&sub=settings$/.test(r.url); });
  };
  page.$('#DAYS').val('3650').trigger('change');
  await until(function() { return 1 === saves().length; });
  check('a changed setting is sent, and the notices wait for its answer',
    1 === saves().length && 1 === page.asked().length, JSON.stringify(page.win.sent.map(function(r) { return r.url; })));
  if (saves().length) {
    saves()[0].answer(200, '{"msg":"Saved","title":"Saved"}', 'Content-Type: application/json');
  }
  const again = page.asked()[1];
  check('a saved setting checks the notices again, with fresh=1',
    2 === page.asked().length && /&fresh=1$/.test(again.url), JSON.stringify(page.asked()));
  if (again) {
    answer(again, []);
  }
  check('and the notice goes', '' === page.titles(), page.titles());
  page.$('#DAYS').val('0').trigger('change');
  await until(function() { return 2 === saves().length; });
  if (saves()[1]) {
    saves()[1].answer(500, '{"error":"No","title":"No"}', 'Content-Type: application/json');
  }
  check('a refused save asks for nothing', 2 === saves().length && 2 === page.asked().length);
  // Each action of the Plugins page ends in one function, and that asks.
  const plugins = src('fog/plugin/fog.plugin.list.js');
  const draws = plugins.match(/table\.draw\(false\);[\s\S]*?\n {4,}\}/g) || [];
  check('each plugin action checks the notices again',
    7 === draws.length && draws.every(function(d) { return /refreshShell\(\);/.test(d); })
    && /function refreshShell\(\) \{\s*\$\.fogLoadNotices\(true\);/.test(plugins), draws.length + ': ' + draws.join('---'));

  // ----------------------------------------------------- answers that cross
  page = await open({});
  page.$.fogLoadNotices(true);
  answer(page.asked()[1], [three[1]]);
  answer(page.asked()[0], [three[0]]);
  check('an older answer does not replace a newer one', 'T plugin-update' === page.titles(), page.titles());
  page.$.fogLoadNotices(true);
  page.item(0, 'Hide permanently').trigger('click');
  page.stored()[0].answer(200, '{}', 'Content-Type: application/json');
  answer(page.asked()[2], three);
  check('an answer from before the choice does not bring the notice back',
    'T stored-key' === page.titles() && '1 more' === page.more().text(), page.titles() + ', ' + page.more().text());
  page.item(0, 'Hide permanently').trigger('click');
  page.$('.ajax-page-link').trigger('click');
  check('a link does not abort a choice that is on its way', !page.stored()[1].aborted);
  page.$.fogLoadNotices(true);
  page.asked()[3].answer(500, '', '');
  check('a request that fails leaves the notices as they are', 'T stored-key' === page.titles());

  check('no script error', 0 === page.errors.length, page.errors.join('; '));
  console.log(failures ? failures + ' checks failed' : 'ok all checks passed');
  process.exit(failures ? 1 : 0);
})().catch(function(e) {
  console.log('FAIL: ' + e.stack);
  process.exit(1);
});
NODEEOF
