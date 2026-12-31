'use strict';
// The Remote FOG Servers page in jsdom, for the tests of its script: the HTML of
// tests/lib/remote-server-html.php with the real jQuery, Bootstrap, DataTables,
// fog.common.js and page script. Only the wire is a stand-in.
const fs = require('fs');
const path = require('path');
const cp = require('child_process');

// The answers that are on their way, and how often that number changed.
let underway = 0, changes = 0;

/**
 * Waits until the page is quiet: a full wait in which no answer was on its way
 * or came. On a busy machine one fixed wait can end before the page has drawn.
 */
async function settle(ms) {
  let before;
  do {
    before = changes;
    await new Promise(done => setTimeout(done, ms || 30));
  } while (underway || changes !== before);
}

/** The page for each set of permissions: {name: ['remoteserver.view']}. */
function render(root, permissions) {
  return JSON.parse(cp.execFileSync('php',
    [path.join(root, 'tests/lib/remote-server-html.php'), JSON.stringify(permissions)], {encoding: 'utf8'}));
}

/**
 * Opens a page. servers: the cards, over a ready server.
 *
 * page.answers holds the answer of a read: {sub: body, or a function of the
 * request}. A read with no answer there, and each post, waits in page.sent for
 * its reply(status, body) or drop().
 */
async function open(root, jsdom, html, servers, answers) {
  const errors = [], console = new jsdom.VirtualConsole();
  // jsdom reports an error of a script or an event handler only here.
  console.on('jsdomError', error => errors.push(String(error.detail && error.detail.stack || error.message)));
  const w = new jsdom.JSDOM('<!doctype html><body><input type="hidden" id="pageLength" value="10">' + html + '</body>', {
    runScripts: 'outside-only', pretendToBeVisual: true, virtualConsole: console,
    url: 'https://fog.example/fog/management/index.php?node=remoteserver&sub=list'
  }).window;
  w.Pace = {track: fn => fn(), ignore: fn => fn()};
  const run = file => w.eval(fs.readFileSync(path.join(root, 'packages/web/management/js', file), 'utf8'));
  ['jquery.min.js', 'bootstrap5.bundle.min.js', 'moment.min.js', 'datatables.min.js', 'dataTables.dateTime.min.js',
    'fog/fog.conditional.fields.js', 'fog/fog.common.js'].forEach(run);
  const $ = w.$, page = {w, $, errors, sent: [], reads: [], toasts: [], prefs: [], holdPrefs: false, confirms: 0, forms: []};
  page.servers = servers;
  page.answers = Object.assign({
    getRemoteServerList: () => ({data: page.servers.map(server =>
      Object.assign({name: 'Source ' + server.id, url: 'u', state: 'ready', canPullFirmware: false}, server))})
  }, answers);
  $.fx.off = true;
  w.confirm = () => { page.confirms++; return true; };
  $.fn.dataTable.ext.errMode = (settings, id, text) => errors.push(text);
  $.notifyFromAPI = (answer, jqXHR) => page.toasts.push([jqXHR.status, answer && (answer.msg || answer.error) || null]);
  $.notify = (title, text) => page.toasts.push([title, text]);
  $.ajaxTransport('+*', request => ({
    send: (headers, complete) => {
      const query = new URLSearchParams(request.url.split('?')[1]), sub = query.get('sub') || '';
      const one = {
        sub, url: request.url, id: query.get('id'), after: Number(query.get('after')) || 0,
        type: request.type.toUpperCase(), data: Object.fromEntries(new URLSearchParams(request.data || '')),
        reply: (status, body) => complete(status, 'x', {text: JSON.stringify(body)}, 'Content-Type: application/json'),
        drop: () => complete(0, 'error', {}, '')
      };
      // The create form of the printer page (#3089): page.printerForm, or it waits.
      if (query.get('node') === 'printer' && sub === 'addModal') {
        one.html = form => complete(form ? 200 : 500, 'x', {text: form}, 'Content-Type: text/html');
        page.forms.push(one);
        if (page.printerForm) {
          one.html(page.printerForm);
        }
        return;
      }
      if (query.get('node') !== 'remoteserver' || !/^(get|pick|unlink|accept|set|pull|test|add|edit|delete|map)/i.test(sub)) {
        page.prefs.push(one);
        if (!page.holdPrefs) {
          one.reply(200, {});
        }
        return;
      }
      if (one.type === 'GET') {
        page.reads.push(one);
        const answer = page.answers[sub];
        if (answer) {
          underway++;
          changes++;
          setTimeout(() => {
            underway--;
            changes++;
            one.reply(200, typeof answer === 'function' ? answer(one) : answer);
          }, 1);
          return;
        }
      }
      page.sent.push(one);
    },
    abort: () => {}
  }));
  run('fog/remoteserver/fog.remoteserver.list.js');
  await settle();

  page.settle = settle;
  page.card = id => $('.remoteserver-card[data-id="' + id + '"]');
  // A button of a card or of a list, by the last part of its class.
  page.btn = (id, name) => page.card(id).find('.remoteserver-' + name);
  // A real click: a button that is off does nothing.
  page.click = async (id, name) => { page.btn(id, name)[0].click(); await settle(); };
  page.press = async selector => { $(selector)[0].click(); await settle(); };
  page.box = (id, kind) => page.card(id).find('.remoteserver-' + kind);
  page.table = (id, kind) => $('#remoteserver-' + kind + '-' + id).DataTable();
  page.rows = (id, kind) => $('#remoteserver-' + kind + '-' + id + ' > tbody > tr').get()
    .filter(tr => !$(tr).find('td.dt-empty').length);
  page.cells = (id, kind, at) => page.rows(id, kind).map(tr => $(tr).children().eq(at).text());
  // Ticks the rows with these names, by a click on each.
  page.tick = async (id, kind, ...names) => {
    names.forEach(name => $(page.rows(id, kind).find(tr => $(tr).children().first().text() === name)).children().first().trigger('click'));
    await settle(10);
  };
  page.ticked = (id, kind) => page.table(id, kind).rows({selected: true}).data().toArray().map(row => row.name);
  // The names of the buttons of a list that are on.
  page.on = (id, kind) => page.box(id, kind).find('.btn-actionbox button[class*=remoteserver-]').get()
    .filter(b => !b.disabled).map(b => /remoteserver-([a-z-]+)$/.exec(b.className)[1]);
  page.last = () => page.sent[page.sent.length - 1];
  page.posts = () => page.sent.filter(one => one.type === 'POST').map(one => [one.sub, one.data]);
  page.shows = name => $('#remoteserver-' + name + '-modal').hasClass('show');
  page.names = name => $('#remoteserver-' + name + '-modal .remoteserver-rows-names li').get().map(li => $(li).text());
  return page;
}

module.exports = {render, open, settle};
