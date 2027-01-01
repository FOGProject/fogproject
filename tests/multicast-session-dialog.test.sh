#!/bin/bash
#
# The create session dialog of the image list, the image edit page and
# Tasks > Active Multicast Tasks, in the browser's half.
#
# The server sends an empty dialog. The script fetches the form each time it
# opens, so the script decides which image is chosen, which generations show,
# and what a failed post leaves on screen.
#
# This EXECUTES fog.image.list.js, fog.image.edit.js, fog.task.list.js and the
# whole of fog.common.js on a real DOM (jsdom) with the real jQuery. Only the
# wire (an ajax transport), Bootstrap's modal, the DataTables and the form
# widgets are stubbed.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node or jsdom missing the test FAILS if CI is set, and
# prints SKIP otherwise.
#
# Usage: bash tests/multicast-session-dialog.test.sh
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

export FOG_TEST_ROOT="$ROOT"
node - "$JSDIR" <<'NODEEOF'
const fs = require('fs');
const path = require('path');
const os = require('os');
const cp = require('child_process');

function missing(msg) {
  if (process.env.CI) {
    console.log('FAIL: ' + msg);
    process.exit(1);
  }
  console.log('SKIP: ' + msg);
  process.exit(0);
}

function findJsdom() {
  const roots = [];
  if (process.env.FOG_JSDOM_PATH) {
    roots.push(process.env.FOG_JSDOM_PATH);
    roots.push(path.join(process.env.FOG_JSDOM_PATH, 'node_modules'));
  }
  roots.push(process.env.FOG_TEST_ROOT);
  const npx = path.join(os.homedir(), '.npm', '_npx');
  try {
    fs.readdirSync(npx).forEach(function(d) {
      roots.push(path.join(npx, d, 'node_modules'));
    });
  } catch (e) { /* no npx cache */ }
  try {
    roots.push(cp.execSync('npm root -g', {stdio: ['ignore', 'pipe', 'ignore']})
      .toString().trim());
  } catch (e) { /* no npm */ }
  for (const r of roots) {
    try {
      return require(require.resolve('jsdom', {paths: [r]}));
    } catch (e) { /* try the next root */ }
    try {
      if (fs.existsSync(path.join(r, 'package.json'))
        && /jsdom/.test(fs.readFileSync(path.join(r, 'package.json'), 'utf8'))) {
        return require(r);
      }
    } catch (e) { /* try the next root */ }
  }
  return null;
}

const jsdom = findJsdom();
if (!jsdom) {
  missing('jsdom was not found (set FOG_JSDOM_PATH, or npm install jsdom)');
}

const JSDIR = process.argv[2];
let failures = 0;
function check(name, cond, got) {
  if (cond) {
    console.log('ok  ' + name);
  } else {
    console.log('FAIL: ' + name + (got === undefined ? '' : ' (got ' + got + ')'));
    failures++;
  }
}

// What ImageManagement::sessionCreateModal() answers, cut to what matters.
const catalog = {
  5: {'archive:1': {label: 'Gen one of five', disabled: false}},
  9: {'archive:2': {label: 'Gen two of nine', disabled: false}}
};
const formHtml = '<form class="" id="session-create-form" method="post"'
  + ' action="../management/index.php?node=image&sub=multicast&tab=session-create">'
  + '<label for="sessionname">Name</label>'
  + '<input type="text" name="sessionname" id="sessionname"/>'
  + '<label for="image">Image</label>'
  + '<select class="fog-select2" name="image" id="image"><option value="">-</option>'
  + '<option value="5">five - (5)</option><option value="9">nine - (9)</option></select>'
  + '<select name="archiveGeneration" id="archiveGeneration" data-multicast-generations="'
  + JSON.stringify(catalog).replace(/"/g, '&quot;') + '">'
  + '<option value="current">Current</option></select>'
  + '<input type="checkbox" name="sessionshutdown" id="shutdown"/></form>';
// What ImageManagement::sessionCreateDialog() prints.
const dialog = '<div id="session-create-modal"><div id="session-create-holder"></div>'
  + '<button id="session-create-dismiss" type="button">Cancel</button>'
  + '<button id="session-create-confirm" type="button">Create</button></div>';

function newPage(url, body) {
  const dom = new jsdom.JSDOM('<!doctype html><body></body>', {
    runScripts: 'outside-only',
    url: url
  });
  const w = dom.window;
  const run = function(rel) {
    w.eval(fs.readFileSync(path.join(JSDIR, rel), 'utf8'));
  };
  run('jquery.min.js');
  w.Pace = {track: function(fn) { fn(); }, ignore: function(fn) { fn(); }};
  run('fog/fog.common.js');
  const $ = w.$;
  const page = {w: w, $: $, run: run, gets: [], posts: [], toasts: [],
    answers: [], select2: [], held: null};
  $.notifyFromAPI = function(res) { page.toasts.push(res); };
  $.notify = function(title, msg) { page.toasts.push({title: title, msg: msg}); };
  $.fn.setLoading = function() { return this; };
  $.fn.select2 = function(opts) {
    page.select2.push(opts);
    return this;
  };
  $.fn.modal = function(act) {
    if (act === 'show') {
      this.addClass('show').trigger('show.bs.modal').trigger('shown.bs.modal');
    } else if (act === 'hide') {
      this.removeClass('show').trigger('hide.bs.modal').trigger('hidden.bs.modal');
    }
    return this;
  };
  $.hideModal = function(m) { m.modal('hide'); };
  $.ajaxTransport('+*', function(opts) {
    return {
      send: function(headers, complete) {
        const done = function(a) {
          complete(a.status, a.status < 300 ? 'OK' : 'Bad Request',
            {text: typeof a.body === 'string' ? a.body : JSON.stringify(a.body)},
            'Content-Type: ' + (typeof a.body === 'string'
              ? 'text/html' : 'application/json'));
        };
        if (opts.type.toUpperCase() === 'GET') {
          page.gets.push(opts.url);
          if (page.hold) {
            page.held = function() { done({status: 200, body: formHtml}); };
            return;
          }
          done({status: 200, body: formHtml});
        } else {
          page.posts.push({url: opts.url, data: opts.data});
          if (page.holdPost) {
            page.held = function() {
              done({status: 201, body: {msg: 'Session created!', title: 'Session Create Success'}});
            };
            return;
          }
          done(page.answers.shift()
            || {status: 201, body: {msg: 'Session created!',
              title: 'Session Create Success'}});
        }
      },
      abort: function() {}
    };
  });
  w.document.body.innerHTML = body + dialog;
  return page;
}

const q = function(page, sel) { return page.$('#session-create-holder ' + sel); };
const options = function(page) {
  return q(page, '[name="archiveGeneration"] option').map(function() {
    return page.$(this).text();
  }).get().join('|');
};
const close = function(page) { page.$('#session-create-modal').modal('hide'); };

// ---------------------------------------------------------------- the list
const rows = {5: {id: 5, name: 'five', engine: 'partclone'}, 9: {id: 9, name: 'nine', engine: 'partclone'},
  12: {id: 12, name: 'off', engine: 'partclone'}, 14: {id: 14, name: 'win11', engine: 'wim'}};
let ticked = [], onSelect = null;
const list = newPage('http://localhost/fog/management/index.php?node=image&sub=list',
  '<table id="dataTable"><thead><tr><th data-col="mainlink"></th></tr></thead></table>'
  + '<div class="btn-actionbox"><div class="btn-group">'
  + '<button id="quicktask-8" class="quicktask" type="button" disabled>Multi-Cast</button>'
  + '</div></div>');
list.$.fn.slider = function() { return this; };
list.$.fn.mirror = function() { return this; };
const selected = {
  data: function() { return ticked.map(function(id) { return rows[id]; }); },
  count: function() { return ticked.length; }
};
const listTable = {rows: function() { return selected; }};
list.$.registerListPage = function(opts) {
  onSelect = opts.onSelect;
  return listTable;
};
list.run('fog/image/fog.image.list.js');
const tick = function(ids) {
  ticked = ids;
  onSelect(selected, listTable);
};
const button = list.$('#quicktask-8');
const location = list.w.location.href;

tick([5]);
check('one tick enables Multi-Cast', !button.prop('disabled'));
tick([5, 9]);
check('two ticks disable it', button.prop('disabled'));
tick([]);
check('no tick disables it', button.prop('disabled'));
tick([14]);
check('a WIM image disables it, because FOG refuses a multicast of one', button.prop('disabled'));
check('nothing is fetched before the dialog opens', list.gets.length === 0);

tick([5]);
button.trigger('click');
check('the dialog opens and fetches the form from the image page',
  list.$('#session-create-modal').hasClass('show') && list.gets.length === 1
  && list.gets[0] === '../management/index.php?node=image&sub=sessionCreateModal',
  list.gets.join());
check('the ids and label targets carry the prefix',
  q(list, '#mcast-realform').length === 1 && q(list, '#mcast-image').length === 1
  && q(list, 'label[for="mcast-image"]').length === 1 && q(list, '#image').length === 0
  && q(list, 'form').attr('data-id-prefix') === 'mcast-');
check('the POST names stay', q(list, '[name="image"]').length === 1
  && q(list, '[name="sessionname"]').length === 1);
check('the ticked image is chosen, with its generations',
  q(list, '[name="image"]').val() === '5' && options(list) === 'Current|Gen one of five',
  q(list, '[name="image"]').val() + ' ' + options(list));
check('the image select drops down inside the dialog',
  list.select2.length === 1 && list.select2[0].dropdownParent[0]
  === list.$('#session-create-modal')[0]);

// Close, then another image: a new fetch, that image and its generations.
close(list);
check('a closed dialog holds no form',
  list.$('#session-create-holder').children().length === 0);
tick([9]);
button.trigger('click');
check('it fetches again each time', list.gets.length === 2);
check('the second image shows its own generations',
  q(list, '[name="image"]').val() === '9' && options(list) === 'Current|Gen two of nine',
  q(list, '[name="image"]').val() + ' ' + options(list));

// A failed post keeps the form and what was typed.
q(list, '[name="sessionname"]').val('spring lab');
list.answers = [{status: 400, body: {error: 'Image is not enabled',
  title: 'Session Create Fail'}}];
list.$('#session-create-confirm').trigger('click');
check('the post goes to the one create path', list.posts[0].url
  === '../management/index.php?node=image&sub=multicast&tab=session-create',
  list.posts[0] && list.posts[0].url);
check('a refusal keeps the dialog open with the typed name',
  list.$('#session-create-modal').hasClass('show')
  && q(list, '[name="sessionname"]').val() === 'spring lab'
  && !list.$('#session-create-confirm').prop('disabled'));
check('the refusal is shown',
  list.toasts.length === 1 && list.toasts[0].error === 'Image is not enabled');
list.$('#session-create-confirm').trigger('click');
check('a create closes the dialog and says so',
  !list.$('#session-create-modal').hasClass('show')
  && list.toasts.length === 2 && list.toasts[1].msg === 'Session created!'
  && list.toasts[1].title === 'Session Create Success');
check('the page does not move', list.w.location.href === location);

// A disabled image is not offered by the form. It is added, so that the post
// names it and the server refuses it.
tick([12]);
button.trigger('click');
check('a disabled image is added and chosen',
  q(list, '[name="image"]').val() === '12'
  && q(list, '[name="image"] option[value="12"]').text() === 'off - (12)');
close(list);

// A reply that comes back after its dialog closed draws nothing.
list.hold = true;
tick([5]);
button.trigger('click');
close(list);
list.held();
list.hold = false;
check('a late reply draws nothing',
  list.$('#session-create-holder').children().length === 0);

// A create that answers after another dialog opened leaves that one alone.
list.holdPost = true;
tick([5]);
button.trigger('click');
list.$('#session-create-confirm').trigger('click');
close(list);
tick([9]);
button.trigger('click');
q(list, '[name="sessionname"]').val('second');
list.held();
list.holdPost = false;
check('a late create answer keeps the next dialog and what was typed in it',
  list.$('#session-create-modal').hasClass('show')
  && q(list, '[name="sessionname"]').val() === 'second');
close(list);

// ---------------------------------------------------------------- the edit page
const edit = newPage('http://localhost/fog/management/index.php?node=image&sub=edit&id=9',
  '<input class="imagepath-input" value="x"/>'
  + '<button id="image-multicast" type="button" data-image="9"'
  + ' data-label="nine - (9)">Multi-Cast</button>');
edit.$.fn.slider = function() { return this; };
edit.$.registerGeneralTab = function() {};
edit.$.registerAssociationTab = function() { return {}; };
edit.run('fog/image/fog.image.edit.js');
edit.$('#image-multicast').trigger('click');
check('the edit page opens the form with its image',
  q(edit, '[name="image"]').val() === '9' && options(edit) === 'Current|Gen two of nine');

// ---------------------------------------------------------------- the tasks tab
const task = newPage('http://localhost/fog/management/index.php?node=task&sub=activemulticast',
  '<input type="hidden" id="task-initial-tab" value="multicast" data-pause="Pause" data-continue="Continue"/>'
  + '<ul class="nav-tabs"><li><a class="nav-link active" role="tab" href="#multicast">M</a></li></ul>'
  + '<div id="multicast" class="tab-pane active">'
  + '<table id="active-multicast-table"><thead><tr><th></th><th></th><th></th>'
  + '<th></th><th></th><th></th><th></th></tr></thead></table>'
  + '<button id="task-session-create" type="button">Create session</button></div>');
let columns = null, draws = 0;
const taskTable = {
  draw: function() { draws++; return this; },
  on: function() { return this; },
  search: function() { return this; },
  ajax: {reload: function() { reloads++; }},
  button: function(name) { return {text: function(text) { label = name + text; }}; },
  rows: function() { return {count: function() { return 0; }}; }
};
const ticks = [];
task.w.setTimeout = function(fn, ms) { if (ms === 5000) { ticks.push(fn); } return 0; };
task.$.fn.registerTable = function(onSel, opts) {
  columns = opts.columns;
  pause = (opts.extraButtons || [])[0];
  return taskTable;
};
let pause = null, label = '', reloads = 0;
task.$.escapeHtml = function(text) { return String(text); };
task.$.fn.dataTable = {render: {text: function() { return function(d) { return d; }; }}};
task.run('fog/task/fog.task.list.js');
check('the tab lists the image, the progress and the site',
  columns && columns.map(function(c) { return c.data; }).join()
    === 'name,imagename,clients,starttime,taskstatename,percent,sitename',
  columns && columns.map(function(c) { return c.data; }).join());
// Pause is one state for all the lists, and a button in the toolbar of each.
check('the list has Pause after its other buttons', pause && /fa-pause.* Pause$/.test(pause.text()));
const poll = function() { reloads = 0; ticks.pop()(); return reloads; };
check('the list refreshes on its own', poll() === 1);
pause.action();
check('the button says Continue then', /^taskPause:name.*fa-play.* Continue$/.test(label), label);
check('a pause stops it', poll() === 0);
reloads = 0;
pause.action();
check('a resume refreshes at once', reloads === 1, reloads);
check('and goes on after that', poll() === 1);
draws = 0;
task.$('#task-session-create').trigger('click');
check('the tab opens the form with no image chosen',
  q(task, '[name="image"]').val() === '' && options(task) === 'Current');
task.$('#session-create-confirm').trigger('click');
check('a create on the tab redraws the table', task.posts.length === 1 && draws === 1,
  draws);

// ------------------------------------------- an in-page link the server redirects
const follow = function(answered) {
  return new Promise(function(resolve) {
    const page = newPage('http://localhost/fog/management/index.php?node=home',
      '<div id="scripts"></div><div id="ajaxPageWrapper"></div>'
      + '<a class="ajax-page-link" href="../management/index.php?node=image&sub=multicast">M</a>');
    page.$.ajaxSettings.xhr = function() {
      return {responseURL: 'http://localhost/fog/management/index.php' + answered};
    };
    page.$.ajaxTransport('+html', function(opts) {
      return {
        send: function(headers, complete) {
          opts.xhr();
          complete(200, 'OK', {text: '<p>page</p>'}, ['Stylesheets', 'JavaScripts', 'Common-JavaScripts']
            .map(function(n) { return 'X-FOG-' + n + ': []'; }).join('\r\n'));
        },
        abort: function() {}
      };
    });
    page.w.setTimeout(function() {
      page.$.ajaxSetup({dataType: 'html'});
      page.$('.ajax-page-link').trigger('click');
      page.w.setTimeout(function() {
        resolve(page.w.location.search + ' ' + page.w.eval('Common.node'));
      }, 50);
    }, 50);
  });
};
(async function() {
let at = await follow('?node=task&sub=activemulticast&contentOnly=1');
check('a redirected link takes the address of the page that answered',
  at === '?node=task&sub=activemulticast task', at);
at = await follow('?node=image&sub=multicast&contentOnly=true');
check('a link with no redirect keeps its own address',
  at === '?node=image&sub=multicast image', at);

if (failures) {
  console.log(failures + ' check(s) failed');
  process.exit(1);
}
console.log('all checks passed');
process.exit(0);
})().catch(function(e) {
  console.log('FAIL: ' + (e && e.stack || e));
  process.exit(1);
});
NODEEOF
