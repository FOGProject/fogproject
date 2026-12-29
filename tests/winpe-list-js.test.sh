#!/bin/bash
#
# The WinPE Boot Media list in the browser: Add and Delete selected (#3841).
#
# The list holds every row in the browser, so a redraw does not show a media
# that was created or deleted: the page must read the list again. A partial
# delete answers an error, and the list must be read again then too.
#
# This EXECUTES fog.winpe.list.js and the whole of fog.common.js on a real DOM
# (jsdom), with the real jQuery, DataTables and Bootstrap. Only the server is
# a stand-in: an ajax transport with a list of media.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node or jsdom missing the test FAILS if CI is set, and
# prints SKIP otherwise.
#
# Usage: bash tests/winpe-list-js.test.sh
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

// What WinpeManagement::index() draws for a user who may do everything, cut
// to what the scripts use.
const body = '<input type="hidden" id="scrollMode" value="paged">'
  + '<div class="card-body" id="winpe-list"><div class="btn-actionbox">'
  + '<button id="deleteSelected" type="button">Delete selected</button>'
  + '<button id="createnew" type="button">Add</button></div>'
  + '<table id="dataTable"><thead><tr><th>Name</th><th>Description</th>'
  + '<th>Status</th></tr></thead><tbody></tbody></table>'
  + '<div class="modal" id="createnewModal"><div class="modal-dialog"><div class="modal-body">'
  + '<form id="create-form" method="post" enctype="multipart/form-data"'
  + ' action="../management/index.php?node=winpe&sub=add">'
  + '<input type="text" name="winpe" id="winpe" value="">'
  + '<input type="file" name="winpebcd" id="winpebcd">'
  + '<input type="file" name="winpesdi" id="winpesdi">'
  + '<input type="file" name="winpewim" id="winpewim"><div class="filedisp"></div>'
  + '</form></div><button id="send" type="button">Create</button></div></div>'
  + '<div class="modal" id="deleteModal"><div class="modal-dialog">'
  + '<button id="confirmDeleteModal" type="button">Delete {0} {node}</button></div></div></div>';

const dom = new jsdom.JSDOM('<!doctype html><body>' + body + '</body>', {
  runScripts: 'outside-only',
  pretendToBeVisual: true,
  url: 'https://fog.example/fog/management/index.php?node=winpe&sub=list'
});
const win = dom.window;
const run = function(rel) {
  win.eval(fs.readFileSync(path.join(JSDIR, rel), 'utf8'));
};
win.Pace = {track: function(fn) { fn(); }, ignore: function(fn) { fn(); }};
run('jquery.min.js');
run('bootstrap5.bundle.min.js');
run('datatables.min.js');
run('fog/fog.common.js');
const $ = win.$;

// The server: a list of media, what each request was, and the next answer.
const server = {media: [], requests: [], answer: null};
$.ajaxTransport('+*', function(opts) {
  return {
    send: function(headers, complete) {
      const type = opts.type.toUpperCase();
      let status = 200, answer = {data: server.media.slice()};
      if (/\/userpref\//.test(opts.url)) {
        // The grid stores its column layout for the user.
        answer = {};
      } else {
        server.requests.push({type: type, url: opts.url, data: opts.data});
        if ('GET' !== type) {
          [status, answer] = server.answer();
        }
      }
      win.setTimeout(function() {
        complete(status, 'x', {text: JSON.stringify(answer)}, 'Content-Type: application/json');
      }, 1);
    },
    abort: function() {}
  };
});
const lists = function() {
  return server.requests.filter(function(r) { return /sub=getWinpeList/.test(r.url); });
};
const names = function() {
  return $('#dataTable tbody a').map(function() { return $(this).text(); }).get().join('|');
};
const pause = function(ms) {
  return new Promise(function(done) { win.setTimeout(done, ms); });
};
// Waits for a condition, 5 seconds at most.
const until = async function(cond) {
  for (let i = 0; i < 500 && !cond(); i++) {
    await pause(10);
  }
};
const toast = function() { return $('.fog-toast .toast-body').last(); };
// A script may not set the value of a file input. Report a chosen file as a
// browser does, and let the page clear it.
const files = {};
win.document.querySelectorAll('input[type="file"]').forEach(function(el) {
  files[el.name] = '';
  Object.defineProperty(el, 'value', {
    configurable: true,
    get: function() { return files[el.name]; },
    set: function(v) { files[el.name] = String(v); }
  });
});

(async function() {
  const mark = '<img src=x onerror=alert(1)>';
  server.media = [
    {id: 1, name: 'one', description: mark, status: 'Ready'},
    {id: 2, name: 'two', description: '', status: 'Ready'},
    {id: 3, name: mark, description: '', status: 'Ready'}
  ];
  run('fog/winpe/fog.winpe.list.js');
  await until(function() { return 3 === $('#dataTable tbody a').length; });
  check('the list shows the media', names().split('|').sort().join('|') === [mark, 'one', 'two'].sort().join('|'), names());
  check('it reads getWinpeList with a GET', lists().length === 1 && lists()[0].type === 'GET');
  check('a name and a description with markup are text', $('#dataTable tbody img').length === 0);
  check('nothing is selected: Delete selected is off', $('#deleteSelected').prop('disabled') === true);

  // ------------------------------------------------------------- a create
  $('#createnew').trigger('click');
  await until(function() { return $('#createnewModal').hasClass('show'); });
  check('Add opens the dialog', $('#createnewModal').hasClass('show'));
  await pause(20);
  $('#winpe').val('three');
  Object.keys(files).forEach(function(k) { files[k] = 'C:\\fakepath\\' + k; });
  server.answer = function() {
    server.media.push({id: 4, name: 'three', description: '', status: 'Ready'});
    return [201, {msg: 'WinPE boot media added!', title: 'ok'}];
  };
  $('#send').trigger('click');
  await until(function() { return /three/.test(names()) && !$('#createnewModal').hasClass('show'); });
  const create = server.requests.filter(function(r) { return r.type === 'POST'; });
  check('Create posts the form to sub=add, one time',
    create.length === 1 && /node=winpe&sub=add$/.test(create[0].url) && create[0].data.get('winpe') === 'three');
  check('after a create the list is read again', lists().length === 2, lists().length);
  check('and it shows the new media', /three/.test(names()), names());
  await pause(20);
  check('after a create the dialog is closed and its files are cleared',
    !$('#createnewModal').hasClass('show') && Object.keys(files).every(function(k) { return files[k] === ''; }),
    JSON.stringify(files));

  // ------------------------------------------------------------- a refused create
  server.answer = function() { return [400, {error: 'Choose all three files.', title: 'no'}]; };
  $('#createnew').trigger('click');
  await until(function() { return $('#createnewModal').hasClass('show'); });
  await pause(20);
  $('#winpe').val('four');
  $('#send').trigger('click');
  await until(function() { return /Choose all three/.test(toast().text()); });
  check('after a refused create the dialog stays open', $('#createnewModal').hasClass('show'));
  check('and the list is not read again', lists().length === 2, lists().length);
  $('#createnewModal').modal('hide');
  await until(function() { return !$('#createnewModal').hasClass('show'); });

  // ------------------------------------------------------------- a delete
  const table = $('#dataTable').DataTable();
  const remove = async function(ids, answer) {
    server.requests.length = 0;
    server.answer = answer;
    table.rows(ids.map(function(id) { return '#' + id; })).select();
    $('#deleteSelected').trigger('click');
    await until(function() { return $('#deleteModal').hasClass('show'); });
    await pause(20);
    $('#confirmDeleteModal')[0].click();
    await until(function() { return lists().length > 0; });
    await pause(50);
    return server.requests.filter(function(r) { return r.type === 'POST'; });
  };
  const gone = function(ids) {
    server.media = server.media.filter(function(m) { return ids.indexOf(m.id) < 0; });
  };
  table.rows('#1').select();
  check('a selected row turns Delete selected on', $('#deleteSelected').prop('disabled') === false);
  table.rows().deselect();
  let posts = await remove([1, 2], function() {
    gone([1, 2]);
    return [200, {msg: 'Deleted: one, two.', title: 'ok'}];
  });
  check('Delete selected posts the IDs to deletemulti, one time',
    posts.length === 1 && /node=winpe&sub=deletemulti$/.test(posts[0].url)
    && /remitems%5B%5D=1&remitems%5B%5D=2/.test(posts[0].data), JSON.stringify(posts));
  check('the dialog says how many boot media', /^Delete 2 boot media/.test($('#confirmDeleteModal').text()),
    $('#confirmDeleteModal').text());
  check('after a delete the list is read again', lists().length === 1, lists().length);
  check('and the deleted media are gone', names().split('|').sort().join('|') === [mark, 'three'].join('|'), names());
  check('after a delete Delete selected is off', $('#deleteSelected').prop('disabled') === true);

  // A partial delete answers 500 and names what is left.
  const said = 'Deleted: three.\nNot deleted: ' + mark + '. This WinPE media is used by the iPXE menu entry x.';
  posts = await remove([3, 4], function() {
    gone([4]);
    return [500, {error: said, title: 'Remove Fail'}];
  });
  check('after a partial delete the list is read again', posts.length === 1 && lists().length === 1, lists().length);
  check('and it shows only the media that is left', names() === mark, names());
  check('that media stays selected, and Delete selected stays on',
    table.rows({selected: true}).ids().toArray().join() === '3' && $('#deleteSelected').prop('disabled') === false);
  check('the answer is shown as text, a name with markup too',
    toast().text() === said && $('.fog-toast img').length === 0, toast().text());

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
