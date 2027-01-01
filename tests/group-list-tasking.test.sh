#!/bin/bash
#
# Deploy, Multi-Cast and Queue Task on the group list, in the browser's half.
#
# The post carries the ticked ids in one field, and only the script can put
# them there. So the script is what decides which groups are tasked.
#
# This EXECUTES fog.group.list.js and the whole of fog.common.js on a real DOM
# (jsdom) with the real jQuery. Only the wire (an ajax transport), Bootstrap's
# modal, the list's DataTable and the form's widgets are stubbed.
#
# jsdom is found from FOG_JSDOM_PATH, then the repo, ~/.npm/_npx and the
# global npm root. With node or jsdom missing the test FAILS if CI is set, and
# prints SKIP otherwise.
#
# Usage: bash tests/group-list-tasking.test.sh
# Exit status 0 = pass (or a local skip), 1 = fail.

set -u

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
JSDIR="$ROOT/packages/web/management/js"
JS="$JSDIR/fog/fog.common.js"
LIST="$JSDIR/fog/group/fog.group.list.js"
JQ="$JSDIR/jquery.min.js"

missing() {
    if [ -n "${CI:-}" ]; then
        echo "FAIL: $1"
        exit 1
    fi
    echo "SKIP: $1"
    exit 0
}

command -v node >/dev/null 2>&1 || missing "node is not installed"
for f in "$JS" "$LIST" "$JQ"; do
    [ -f "$f" ] || { echo "FAIL: $f not found"; exit 1; }
done

export FOG_TEST_ROOT="$ROOT"
node - "$JS" "$JQ" "$LIST" <<'NODEEOF'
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

let failures = 0;
function check(name, cond, got) {
  if (cond) {
    console.log('ok  ' + name);
  } else {
    console.log('FAIL: ' + name + (got === undefined ? '' : ' (got ' + got + ')'));
    failures++;
  }
}

const dom = new jsdom.JSDOM('<!doctype html><body></body>', {
  runScripts: 'outside-only',
  url: 'http://localhost/fog/management/index.php?node=group&sub=list'
});
const w = dom.window;
w.eval(fs.readFileSync(process.argv[3], 'utf8'));
w.Pace = {track: function(fn) { fn(); }, ignore: function(fn) { fn(); }};
w.eval(fs.readFileSync(process.argv[2], 'utf8'));
const $ = w.$;

$.notifyFromAPI = function() {};
$.bindMulticastGeneration = function() {};
w.Common.iCheck = function() {};
$.fn.setLoading = function() { return this; };
$.fn.datetimepicker = function() { return this; };
// The real plugin throws when nothing matched. The set form has no schedule.
$.fn.cron = function() {
  if (!this.length) {
    throw new Error('cron() on an empty set');
  }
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

// The list's table: the ticked ids, and what deselect() does to them.
let ticked = [], onSelect = null;
const table = {
  rows: function() {
    return {
      ids: function() { return {toArray: function() { return ticked.slice(); }}; },
      count: function() { return ticked.length; },
      deselect: function() { tick([]); }
    };
  }
};
function tick(ids) {
  ticked = ids;
  onSelect({count: function() { return ids.length; }});
}
$.registerListPage = function(opts) {
  onSelect = opts.onSelect;
  return table;
};

const gets = [], posts = [];
let answers = [];
$.ajaxTransport('+*', function(opts) {
  return {
    send: function(headers, complete) {
      let a;
      if (opts.type.toUpperCase() === 'GET') {
        gets.push(opts.url);
        const single = opts.url.indexOf('sub=deploy&') > -1;
        a = {status: 200, body: {msg: '<form id="group-deploy-form" method="post"'
          + ' action="../management/index.php?node=group&sub='
          + (single ? 'deploy&id=7' : 'deployMulti') + '&type=1">'
          + '<input type="hidden" name="scheduleType" value="instant"></form>'}};
      } else {
        posts.push(opts.data);
        a = answers.shift() || {status: 201, body: {msg: 'ok'}};
      }
      complete(a.status, a.status < 300 ? 'OK' : 'Conflict',
        {text: JSON.stringify(a.body)}, 'Content-Type: application/json');
    },
    abort: function() {}
  };
});

w.document.body.innerHTML = '<div class="btn-actionbox">'
  + '<button id="quicktask-1" class="quicktask" type="button" disabled'
  + ' data-type="1" data-name="Deploy">Deploy</button>'
  + '<button id="queueTask" type="button" disabled>Queue Task</button></div>'
  + '<div id="queueTaskModal"><a href="#" class="queuetaskitem" data-type="8"'
  + ' data-name="Multi-Cast">Multi-Cast</a></div>'
  + '<div id="task-modal"><div class="modal-dialog"><span class="task-name">'
  + '</span><div id="task-form-holder"></div>'
  + '<button id="tasking-send" type="button">Create</button></div></div>';
w.eval(fs.readFileSync(process.argv[4], 'utf8'));

const field = function(data, name) {
  if (typeof data === 'string') {
    return new w.URLSearchParams(data).get(name);
  }
  return data.get(name);
};
const enabled = function() {
  return !$('#quicktask-1').prop('disabled') && !$('#queueTask').prop('disabled');
};
const off = function() {
  return $('#quicktask-1').prop('disabled') && $('#queueTask').prop('disabled');
};

check('the buttons start disabled', off());
tick(['7']);
check('one tick enables the buttons', enabled());
tick([]);
check('no tick disables them again', off());

// One group: the edit page's own form, and no groupIDs.
tick(['7']);
$('#quicktask-1').trigger('click');
check('one group fetches the single form',
  gets[0] === '?node=group&sub=deploy&id=7&type=1', gets[0]);
check('one group adds no groupIDs field',
  $('#group-deploy-form input[name="groupIDs"]').length === 0);
$('#tasking-send').trigger('click');
check('one group posts once, with no groupIDs',
  posts.length === 1 && field(posts[0], 'groupIDs') === null);
check('a created tasking clears the ticks', ticked.length === 0, ticked.join());

// Two groups, from the picker: the set form, and the ids in the post.
tick(['7', '9']);
$('#queueTask').trigger('click');
$('.queuetaskitem').trigger('click');
check('two groups fetch the set form with their ids',
  gets[1] === '?node=group&sub=deployMulti&type=8&groupIDs=7%2C9', gets[1]);
// The ticks change behind the open form: the post keeps the ones it opened on.
ticked = ['7'];
let asked = false;
$.taskConflictActions = function(err, form, button, opts) {
  if (asked) {
    return false;
  }
  asked = true;
  opts.resubmit('exclude');
  return true;
};
answers = [{status: 409, body: {error: 'x'}}];
$('#tasking-send').trigger('click');
check('the set posts its ids', field(posts[1], 'groupIDs') === '7,9',
  field(posts[1], 'groupIDs'));
check('the re-post after a 409 keeps them',
  posts.length === 3 && field(posts[2], 'groupIDs') === '7,9'
  && field(posts[2], 'conflicts') === 'exclude');
check('the set clears the ticks too', ticked.length === 0, ticked.join());

// More groups than the URL holds: the count in the URL, every id in the post.
const many = [];
for (let i = 1; i <= 1200; i++) {
  many.push(String(i));
}
tick(many.slice(0, 200));
$('#quicktask-1').trigger('click');
check('200 groups still send their ids',
  gets[2].indexOf('&groupIDs=') > -1 && gets[2].indexOf('count=') < 0);
$('#task-modal').modal('hide');
tick(many);
$('#quicktask-1').trigger('click');
check('1,200 groups send only the count',
  gets[3] === '?node=group&sub=deployMulti&type=1&count=1200', gets[3]);
$('#tasking-send').trigger('click');
check('1,200 groups post every ticked id',
  field(posts[3], 'groupIDs') === many.join(','));

// The buttons below a list: what to select, and the arrow of a split button.
$('body').append('<div id="wrap"></div><div class="btn-actionbox" data-select-hint="rows first">'
  + '<button id="main" disabled></button><button id="arrow" class="dropdown-toggle-split"></button>'
  + '<ul class="dropdown-menu"><li><button id="one" class="dropdown-item" disabled data-hint="two rows"></button></li>'
  + '<li><button id="any" class="dropdown-item" disabled></button></li></ul>'
  + '<button id="own" title="mine" disabled></button><button id="add"></button></div>');
let shown = 3;
const boxTable = {
  table: function() { return {container: function() { return $('#wrap')[0]; }}; },
  rows: table.rows,
  page: {info: function() { return {recordsDisplay: shown}; }}
};
const titles = () => ['main', 'one', 'any', 'own', 'add'].map(id => $('#' + id).attr('title') || '-').join();
ticked = [];
w.fogSyncActionBox(boxTable);
check('no row: a button that is off says what to select', titles() === 'rows first,two rows,rows first,mine,-', titles());
check('no row: the arrow is off, as every action in its menu', $('#arrow').prop('disabled'));
shown = 0;
w.fogSyncActionBox(boxTable);
check('an empty list: only a hint of the button itself shows', titles() === '-,two rows,-,mine,-', titles());
shown = 3;
w.fogSyncActionBox(boxTable);
check('the list has rows again: the hint is back', titles() === 'rows first,two rows,rows first,mine,-', titles());
// DataTables on a selector that matches nothing: no container and no page info.
const noTable = {
  table: function() { return {container: function() { return null; }}; },
  rows: table.rows,
  page: {info: function() { return undefined; }}
};
check('a page without the table does not throw', w.fogSyncActionBox(noTable).length === 0);
ticked = ['7'];
$('#main, #any').prop('disabled', false);
w.fogSyncActionBox(boxTable);
check('one row: only the action that needs more says so', titles() === '-,two rows,-,mine,-', titles());
check('one row: the arrow is on, as one action of its menu is', !$('#arrow').prop('disabled'));

// A draw that takes the ticked rows away sends no deselect event.
let sync, seen = [];
const later = w.setTimeout;
w.setTimeout = f => f();
w.fogWatchActionBox(Object.assign({on: (e, f) => { sync = f; }}, boxTable), rows => {
  seen.push(rows.count());
  $('#main, #any').prop('disabled', !rows.count());
});
check('at the start the page is not asked', seen.length === 0);
ticked = [];
sync({type: 'draw'});
check('a draw that drops the ticked row turns the buttons and the arrow off',
  seen.join() === '0' && $('#main').prop('disabled') && $('#arrow').prop('disabled') && titles().indexOf('rows first') === 0,
  seen.join() + ' ' + titles());
sync({type: 'draw'});
check('a draw that changes no tick does not ask the page', seen.length === 1);
// A dialog that closes turns the buttons on that its opening turned off.
$('body').append('<div class="modal" id="ask"></div>');
$('#main, #any').prop('disabled', false);
$('#ask').data('fogReenableOnHide', $('#main').get()).trigger('hidden.bs.modal');
check('a dialog that closes with no row ticked leaves the buttons off',
  $('#main').prop('disabled') && $('#any').prop('disabled') && $('#arrow').prop('disabled'), titles());
ticked = ['7'];
$('#ask').data('fogReenableOnHide', $('#main').get()).trigger('hidden.bs.modal');
check('a dialog that closes with a row ticked turns them on', !$('#main').prop('disabled') && !$('#arrow').prop('disabled'));
w.setTimeout = later;

if (failures) {
  console.log(failures + ' check(s) failed');
  process.exit(1);
}
console.log('all checks passed');
process.exit(0);
NODEEOF
