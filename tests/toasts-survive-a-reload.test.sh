#!/bin/bash
#
# A toast is still on the screen after the page reloads for a save (#3922), or
# after a delete, a create or a clone opens another page (#3973).
#
# $.carryToasts() writes the toasts to sessionStorage and the next page shows
# them again. $.reloadKeepingToasts() calls it and reloads.
#
# This EXECUTES the whole of fog.common.js on a real DOM (jsdom), with the real
# jQuery and Bootstrap. Each "page" is a new window, and the sessionStorage
# entry is carried from one to the next, as one browser tab does. jsdom does
# not navigate: a reload or a new location shows as its "Not implemented:
# navigation" report. Real saves, deletes, creates and clones are followed from
# the click to the next page. The last source checks list the reloads and the
# new locations left without the helper.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node or jsdom missing the test FAILS if CI is set, and
# prints SKIP otherwise.
#
# Usage: bash tests/toasts-survive-a-reload.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
JSDIR="$ROOT/packages/web/management/js"

missing() {
    if [ -n "${CI:-}" ]; then
        echo "FAIL: $1"
        exit 1
    fi
    echo "SKIP: $1"
    exit 0
}

command -v node >/dev/null 2>&1 || missing "node is not installed"

node - "$ROOT" "$JSDIR" <<'NODEEOF'
const fs = require('fs');
const path = require('path');
const [ROOT, JSDIR] = process.argv.slice(2);

const jsdom = require(ROOT + '/tests/lib/find-jsdom.js')(ROOT);
if (!jsdom) {
  console.log((process.env.CI ? 'FAIL' : 'SKIP') + ': jsdom is not installed');
  process.exit(process.env.CI ? 1 : 0);
}

let failures = 0;
function check(name, cond, got) {
  if (cond) {
    console.log('ok  ' + name);
  } else {
    console.log('FAIL: ' + name + (got === undefined ? '' : ' (got ' + got + ')'));
    failures++;
  }
}

const KEY = 'fog.toastsOverReload';
const src = function(rel) {
  return fs.readFileSync(path.join(JSDIR, rel), 'utf8');
};
const pause = function(ms) {
  return new Promise(function(done) { setTimeout(done, ms); });
};
// Waits for a result, not for a time: a busy computer needs longer. The caller
// checks the result, so a wait that ends without it still fails there.
const until = async function(isDone, ms) {
  for (const end = Date.now() + ms; !isDone() && Date.now() < end;) {
    await pause(5);
  }
};

// One page load in the tab. opts.entry is what sessionStorage already holds,
// opts.age is how old the entry is on this page, opts.before runs before the
// scripts, opts.body is the page.
async function load(opts) {
  opts = opts || {};
  const page = {reloads: 0, errors: []};
  const console_ = new jsdom.VirtualConsole();
  console_.on('jsdomError', function(e) {
    if (/navigation/.test(e.message)) {
      page.reloads++;
    } else {
      page.errors.push(e.message);
    }
  });
  const dom = new jsdom.JSDOM('<!doctype html><html><body class="' + (opts.cls || '') + '">'
    + (opts.body || '') + '</body></html>', {
    runScripts: 'outside-only',
    pretendToBeVisual: true,
    virtualConsole: console_,
    url: 'https://fog.example/fog/management/index.php?node=network&sub=netdnsrecords'
  });
  const win = dom.window;
  page.run = function(code) { return win.eval(code); };
  if (undefined !== opts.entry && null !== opts.entry) {
    await page.run('sessionStorage.setItem(' + JSON.stringify(KEY) + ','
      + JSON.stringify(opts.entry) + ')');
    // The clock of this page is set from the entry, so the time this test
    // takes on a loaded box does not count as age.
    let at;
    try {
      at = JSON.parse(opts.entry).at;
    } catch (e) { /* a bad entry has no time */ }
    if (at) {
      await page.run('Date.now = function() { return ' + (at + (opts.age || 0)) + '; };');
    }
  }
  if (opts.before) {
    await page.run(opts.before);
  }
  await page.run('window.Pace = {track: function(fn) { fn(); }, ignore: function(fn) { fn(); }};');
  await page.run(src('jquery.min.js'));
  await page.run(src('bootstrap5.bundle.min.js'));
  await page.run(src('fog/fog.common.js'));
  // The page shows a carried message in a ready handler. This one runs after it.
  await new Promise(function(done) { win.jQuery(function() { done(); }); });
  // What a reader of the screen sees, in order.
  page.toasts = async function() {
    return JSON.parse(await page.run(
      'JSON.stringify(jQuery(".fog-toast").map(function() {'
      + ' var t = jQuery(this); return {'
      + ' title: t.find("strong").text(),'
      + ' text: t.find(".toast-body").contents().filter(function() { return 3 === this.nodeType; }).text(),'
      + ' variant: t.find(".toast-header").attr("class").replace(/.*text-bg-/, ""),'
      + ' href: t.find(".toast-body a").attr("href") || null,'
      + ' link: t.find(".toast-body a").text() || null,'
      + ' stays: false === bootstrap.Toast.getInstance(this)._config.autohide,'
      + ' delay: bootstrap.Toast.getInstance(this)._config.delay,'
      + ' tags: t.find("strong *, .toast-body b, .toast-body img, .toast-body script").length'
      + ' }; }).get())'));
  };
  page.entry = async function() {
    return page.run('sessionStorage.getItem(' + JSON.stringify(KEY) + ')');
  };
  return page;
}

const entryOf = function(notes) {
  return JSON.stringify({at: 1000000, notes: notes});
};
const one = {type: 'success', title: 'Saved', text: 'It is saved.', stay: false, link: null};

(async function() {
  // ------------------------------------------------- two toasts, one reload
  let page = await load();
  await page.run('jQuery.notify("First", "one\\ntwo", "warning");'
    + 'jQuery.notify("Second", "kept", "success", true, {url: "?node=image", text: "Open"});');
  await page.run('jQuery.reloadKeepingToasts()');
  await until(function() { return page.reloads; }, 5000);
  check('the helper reloads the page', 1 === page.reloads, page.reloads);
  const written = await page.entry();
  let next = await load({entry: written});
  let seen = await next.toasts();
  check('both toasts come back, in order, once each',
    'First|Second' === seen.map(function(t) { return t.title; }).join('|'), JSON.stringify(seen));
  check('with their type, text and whether they stay',
    2 === seen.length && 'warning' === seen[0].variant && 'one\ntwo' === seen[0].text
    && false === seen[0].stays && true === seen[1].stays && 'success' === seen[1].variant,
    JSON.stringify(seen));
  check('with their link',
    2 === seen.length && '?node=image' === seen[1].href && 'Open' === seen[1].link, JSON.stringify(seen));
  check('with the full 8 seconds', 2 === seen.length && 8000 === seen[0].delay, JSON.stringify(seen));
  check('the entry is removed', null === await next.entry(), await next.entry());
  const third = await load({entry: await next.entry()});
  check('a second reload shows nothing', 0 === (await third.toasts()).length);

  // ------------------------------------------- a closed toast is not carried
  page = await load();
  await page.run('jQuery.notify("Gone", "x"); jQuery.notify("Here", "y");');
  await pause(400);
  await page.run('bootstrap.Toast.getInstance(jQuery(".fog-toast")[0]).hide();');
  await page.run('jQuery.reloadKeepingToasts()');
  next = await load({entry: await page.entry()});
  seen = await next.toasts();
  check('a closing toast is not carried', 'Here' === seen.map(function(t) { return t.title; }).join('|'),
    JSON.stringify(seen));

  // ----------------------------------------------- equal toasts still merge
  next = await load({entry: entryOf([one])});
  await next.run('jQuery.notify("Saved", "It is saved.", "success");');
  seen = await next.toasts();
  check('an equal toast merges into a restored one', 1 === seen.length && 'Saved (\u00d72)' === seen[0].title,
    JSON.stringify(seen));

  // ------------------------------------------------------------- who asks
  next = await load({entry: entryOf([one]), age: 10000});
  check('an entry 10 seconds old is shown', 1 === (await next.toasts()).length);
  next = await load({entry: entryOf([one]), age: 10001});
  check('an entry older than 10 seconds is thrown away',
    0 === (await next.toasts()).length && null === await next.entry());
  next = await load({entry: entryOf([one]), cls: 'login-page'});
  check('the sign-in page throws the entry away',
    0 === (await next.toasts()).length && null === await next.entry());

  // ------------------------------------------------------------- errors
  const bad = ['{not json', 'null', '{}', '{"notes":[]}', JSON.stringify({at: Date.now(), notes: 5}),
    JSON.stringify({at: Date.now(), notes: [null]})];
  for (const entry of bad) {
    next = await load({entry: entry});
    check('a bad entry shows nothing and raises no error: ' + entry,
      0 === (await next.toasts()).length && 0 === next.errors.length && null === await next.entry(),
      next.errors.join(';'));
  }
  const blocked = 'Object.defineProperty(window, "sessionStorage", {configurable: true,'
    + ' get: function() { throw new Error("blocked"); }});';
  const full = 'Storage.prototype.setItem = function() { throw new Error("full"); };';
  for (const [name, before] of [['blocked', blocked], ['full', full]]) {
    page = await load({before: before});
    await page.run('jQuery.notify("Saved", "x"); jQuery.reloadKeepingToasts();');
    await until(function() { return page.reloads; }, 5000);
    check('with sessionStorage ' + name + ' the page still reloads, with no error',
      1 === page.reloads && 0 === page.errors.length, page.reloads + ' ' + page.errors.join(';'));
  }

  // ------------------------------------------------------------- edge input
  const mark = '<b>bold</b><script>window.ran = 1</script>';
  page = await load();
  await page.run('jQuery.notify(' + JSON.stringify(mark) + ',' + JSON.stringify(mark) + ');'
    + 'jQuery.reloadKeepingToasts();');
  next = await load({entry: await page.entry()});
  seen = await next.toasts();
  check('markup in a title and a text stays text',
    1 === seen.length && mark === seen[0].title && mark === seen[0].text && 0 === seen[0].tags
    && undefined === await next.run('window.ran'), JSON.stringify(seen));
  const links = ['javascript:alert(1)', '//evil.example/?node=x', 'data:text/html,x'];
  next = await load({entry: entryOf(links.map(function(url, i) {
    return {type: 'success', title: 't' + i, text: 'x', stay: true, link: {url: url, text: 'go'}};
  }))});
  seen = await next.toasts();
  check('a link that is not a page of this server is left out',
    3 === seen.length && seen.every(function(t) { return null === t.href; }), JSON.stringify(seen));

  // ------------------------------------------- a real save, click to next page
  // The reservation form of the DHCP Leases page: there is no Reservations
  // table, so the page loads again.
  page = await load({body: '<div id="reservations"><div class="modal" id="reservationModal">'
    + '<form id="reservation-form"></form><button type="button" id="reservationSave">x</button></div></div>'});
  await page.run('jQuery.ajaxTransport("+*", function() { return {send: function(h, done) {'
    + ' setTimeout(function() { done(200, "OK", {text: JSON.stringify({msg: "The address is reserved.", title: "Reservation"})},'
    + ' "Content-Type: application/json"); }, 1); }, abort: function() {}}; });');
  await page.run(src('fog/network/fog.network.netreservations.js'));
  await page.run('jQuery("#reservationSave").trigger("click");');
  await until(function() { return page.reloads; }, 5000);
  check('the save reloads the page', 1 === page.reloads, page.reloads);
  next = await load({entry: await page.entry()});
  seen = await next.toasts();
  check('and its message is on the next page',
    1 === seen.length && 'Reservation' === seen[0].title && 'The address is reserved.' === seen[0].text, JSON.stringify(seen));

  // ------------------------------- a message, then another page (#3973)
  // Every request is answered with opts.reply and opts.status.
  const follow = async function(opts) {
    const p = await load({body: opts.body, before: opts.before});
    await p.run('jQuery.fx.off = true; jQuery.ajaxTransport("+*", function() { return {send: function(h, done) {'
      + ' setTimeout(function() { done(' + (opts.status || 200) + ', "x", {text: '
      + JSON.stringify(JSON.stringify(opts.reply)) + '}, "Content-Type: application/json"); }, 1); },'
      + ' abort: function() {}}; });');
    await p.run(opts.wire);
    await p.run(opts.click);
    // Less than the two seconds that the delete once waited.
    await until(function() { return opts.status ? p.run('jQuery(".fog-toast").length') : p.reloads; }, 1500);
    // A second reload, or one after a refusal, shows here.
    await pause(20);
    return p;
  };
  const deleteForm = '<form id="general-form"><button type="button" id="general-send"></button>'
    + '<button type="button" id="general-delete"></button></form>'
    + '<div class="modal" id="deleteModal"><div class="modal-dialog">'
    + '<button type="button" id="confirmDeleteModal"></button></div></div>';
  const flows = [
    ['a delete on an edit page', {
      body: deleteForm,
      wire: 'jQuery.registerGeneralTab({formSel: "#general-form"});',
      click: 'jQuery("#general-delete").trigger("click"); jQuery("#confirmDeleteModal").trigger("click");',
      reply: {title: 'Delete Success', msg: 'Image <b>one</b> deleted!'}
    }],
    ['a new storage sync item', {
      body: '<form id="syncpath-create-form" method="post" action="x"></form><button id="send"></button>',
      wire: src('fog/syncpath/fog.syncpath.add.js'),
      click: 'jQuery("#send").trigger("click");',
      reply: {title: 'Create Success', msg: 'Sync <b>one</b> added!', id: 4}
    }],
    ['a clone of an iPXE menu entry', {
      body: '<form id="ipxe-general-form"><input name="params"></form><button id="general-clone"></button>',
      wire: 'jQuery.fn.ipxeScriptEditor = function() { return null; };' + src('fog/ipxe/fog.ipxe.edit.js'),
      click: 'jQuery("#general-clone").trigger("click");',
      reply: {title: 'Clone Success', msg: 'Entry <b>one</b> cloned!', object: {id: 5}}
    }],
    ['the start of an impersonation', {
      body: '<input id="impersonate-target" value="3"><button id="impersonate-send"></button>',
      wire: src('fog/fog.impersonate.js'),
      click: 'jQuery("#impersonate-send").trigger("click");',
      reply: {title: 'Impersonation', msg: 'You act as <b>one</b>.', reload: true}
    }]
  ];
  for (const [name, flow] of flows) {
    page = await follow(flow);
    check(name + ' opens the next page at once', 1 === page.reloads && 0 === page.errors.length,
      page.reloads + ' ' + page.errors.join(';'));
    next = await load({entry: await page.entry()});
    seen = await next.toasts();
    check(name + ': its message is on that page once, for the full time, as plain text',
      1 === seen.length && flow.reply.title === seen[0].title && flow.reply.msg === seen[0].text
      && 0 === seen[0].tags && 8000 === seen[0].delay && !seen[0].stays, JSON.stringify(seen));
    check(name + ': the page after that one shows nothing', null === await next.entry(), await next.entry());

    page = await follow(Object.assign({}, flow, {status: 500, reply: {title: 'Refused', error: 'No.'}}));
    seen = await page.toasts();
    check(name + ': a refusal stays on the page and carries nothing',
      0 === page.reloads && null === await page.entry() && 1 === seen.length && 'No.' === seen[0].text,
      page.reloads + ' ' + JSON.stringify(seen));

    page = await follow(Object.assign({}, flow, {before: blocked}));
    check(name + ': with sessionStorage blocked the next page still opens',
      1 === page.reloads && 0 === page.errors.length, page.reloads + ' ' + page.errors.join(';'));
  }

  // ------------------------------------------------ the reloads that are left
  // A new location.reload() belongs in $.reloadKeepingToasts() when a message
  // comes before it.
  const left = {};
  // A new location with no $.carryToasts() on the line before it.
  const opened = {};
  (function walk(dir) {
    fs.readdirSync(dir, {withFileTypes: true}).forEach(function(d) {
      const file = path.join(dir, d.name);
      if (d.isDirectory()) {
        walk(file);
        return;
      }
      const rel = path.relative(path.join(JSDIR, 'fog'), file);
      const text = fs.readFileSync(file, 'utf8');
      const n = (text.match(/\blocation\.reload\([^)]*\);/g) || []).length;
      if (n) {
        left[rel] = n;
      }
      const m = (text.replace(/\$\.carryToasts\(\);\s*window\.location\b/g, '')
        .match(/\blocation(\.href)?\s*=(?!=)|\blocation\.(assign|replace)\(/g) || []).length;
      if (m) {
        opened[rel] = m;
      }
    });
  }(path.join(JSDIR, 'fog')));
  const want = {
    // The preferences dialog (no toast), the helper itself, and a Back that
    // could not load its page, or was signed out (no toast).
    'fog.common.js': 4,
    // The sign-in page.
    'fog.login.js': 1,
    // engineJobReload(): no message before it.
    'image/fog.image.edit.js': 1
  };
  check('no other file reloads without the helper',
    JSON.stringify(Object.entries(left).sort()) === JSON.stringify(Object.entries(want).sort()),
    JSON.stringify(left));
  const wantOpened = {
    // The search box, and the page to open when a page load by ajax fails.
    'fog.common.js': 2,
    // Two filters, two downloads and a bare redirect. No message before them.
    'about/fog.about.certificates.js': 1,
    'network/fog.network.netleases.js': 1,
    'network/fog.network.nettopology.js': 1,
    'redirect.js': 1,
    'report/fog.report.panels.js': 1
  };
  check('no other file opens a page without $.carryToasts()',
    JSON.stringify(Object.entries(opened).sort()) === JSON.stringify(Object.entries(wantOpened).sort()),
    JSON.stringify(opened));

  if (failures) {
    console.log('FAIL (' + failures + ')');
    process.exit(1);
  }
  console.log('ok  all checks passed');
  process.exit(0);
}()).catch(function(e) {
  console.log('FAIL: ' + (e && e.stack || e));
  process.exit(1);
});
NODEEOF
