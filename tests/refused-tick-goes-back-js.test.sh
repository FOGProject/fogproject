#!/bin/bash
#
# A box or radio that saves on change goes back to the state of the server when
# the server refuses the change, and sends no second request (#4401). The same
# rule for the association lists is in assoc-untick-refused-js.test.sh.
#
# Runs the four real page scripts in jsdom (tests/lib/fog-page.js), with the
# real $.apiCall() of fog.common.js. Only $.ajax, the lists and the plugins
# that the harness does not load are made here.
#
# Usage: bash tests/refused-tick-goes-back-js.test.sh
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

// Opens a page and runs its script. The inputs of a list come after the
// script, and the draw of that list then binds them, as on the real page.
const load = ({ address, script, body, table, inputs }) => {
  const win = open(body, { address });
  const { $ } = win;
  const requests = [];
  const lists = {};
  // A list that only keeps its draw listeners. A redraw after an accepted
  // change does nothing, so the test sees the box as the person left it.
  const makeList = (id) => {
    const list = {
      drawn: [],
      on: (name, listener) => { if (name === 'draw') { list.drawn.push(listener); } return list; },
      draw: () => list,
      search: () => list,
      table: () => ({ container: () => win.document.createElement('div') }),
      rows: () => ({ count: () => 0, deselect: () => {}, ids: () => ({ toArray: () => [] }) }),
    };
    lists[id] = list;
    return list;
  };
  win.Pace.track = (send) => send();
  win.Pace.ignore = (send) => send();
  $.notifyFromAPI = () => {};
  $.fogLoadNotices = () => {};
  $.ajax = (url, options) => { requests.push(options || url); };
  $.fn.registerTable = function() { return makeList(this.attr('id')); };
  $.fn.dataTable = { render: { text: () => ({}) } };
  $.registerAssociationTab = (options) => makeList(options.slug);
  ['inputmask', 'slider', 'tooltip', 'select2', 'modal', 'cron'].forEach((name) => {
    $.fn[name] = function() { return this; };
  });
  // The settings page of 1.9 calls this one, which every page loads.
  win.eval(fs.readFileSync('packages/web/management/js/fog/fog.conditional.fields.js', 'utf8'));
  win.eval(fs.readFileSync('packages/web/management/js/fog/' + script, 'utf8'));
  if (table) {
    $('#' + table).html('<tbody><tr><td>' + inputs + '</td></tr></tbody>');
    lists[table].drawn.forEach((listener) => listener());
  }
  return { win, requests };
};
const refuse = (request) => request.error({ status: 403, responseJSON: { error: 'No permission' } });
const accept = (request) => request.success({ msg: 'Done' });

// A person clicks one input and the server answers. Gives the number of
// requests of the click, the state of every input after the click, the state
// after the answer, and the number of requests that a refusal adds.
const click = (page, id, answer) => {
  const { win, requests } = load(page);
  const states = () => Array.from(win.document.querySelectorAll('input'), (input) => input.checked);
  const start = requests.length;
  win.document.getElementById(id).click();
  const sent = requests.length - start;
  const clicked = states();
  answer(requests[requests.length - 1]);
  const after = states();
  return [sent, clicked, after, answer === refuse ? requests.length - start - sent : 0];
};

// Each page has the clicked box in the middle of two others, one ticked and
// one not. No other box may change.
const box = (type, id, ticked) => '<input type="checkbox" class="' + type + '" name="' + id + '" id="' + id
  + '" value="1"' + (ticked ? ' checked' : '') + '>';
const boxes = (type, ticked) => box(type, 'first', true) + box(type, 'clicked', ticked) + box(type, 'last', false);
const button = (id) => '<button id="' + id + '" method="post" action="?sub=edit"></button>';
const list = (address, script, table, send, type) => (ticked) => ({
  address,
  script,
  table,
  body: button(send) + '<table id="' + table + '"></table>',
  inputs: boxes(type, ticked),
});
const group = 'storagegroup/fog.storagegroup.edit.js';
const macs = (type) => list('?node=host&sub=edit&id=1', 'host/fog.host.edit.js', 'host-macaddresses-table',
  'macaddress-table-update-image', type);
const pages = {
  'storage group, primary image': list('?node=storagegroup&sub=edit&id=1', group,
    'storagegroup-image-primary-table', 'storagegroup-image-primary-send', 'primary'),
  'storage group, primary snapin': list('?node=storagegroup&sub=edit&id=1', group,
    'storagegroup-snapin-primary-table', 'storagegroup-snapin-primary-send', 'primary'),
  'printer, default': list('?node=printer&sub=edit&id=1', 'printer/fog.printer.edit.js',
    'printer-host-default-table', 'printer-host-default-send', 'default'),
  'host, Ignore Imaging': macs('imageIgnore'),
  'host, Ignore Client': macs('clientIgnore'),
  'host, Pending': macs('pending'),
  'FOG Settings': (ticked) => ({
    address: '?node=about&sub=settings',
    script: 'about/fog.about.settings.js',
    body: '<div id="settings-content">' + boxes('setting', ticked) + '</div>',
  }),
};
Object.keys(pages).forEach((name) => {
  [true, false].forEach((ticked) => {
    const what = name + ': ' + (ticked ? 'untick' : 'tick');
    const old = [true, ticked, false];
    const picked = [true, !ticked, false];
    check('a refused ' + what, [1, picked, old, 0], click(pages[name](ticked), 'clicked', refuse));
    check('an accepted ' + what, [1, picked, picked, 0], click(pages[name](ticked), 'clicked', accept));
  });
});

// The radios as fog.host.edit.js draws them: no name, and the primary of the
// last draw in wasoriginalprimary.
const radio = (id, primary) => '<input belongsto="primaryMacs" type="radio" class="primary" id="' + id
  + '" value="1" wasoriginalprimary="' + (primary ? ' checked" checked' : '"') + '>';
const primaries = { ...macs('primary')(false), inputs: radio('old', true) + radio('picked', false) };
check('a refused primary MAC selects the old one', [1, [false, true], [true, false], 0],
  click(primaries, 'picked', refuse));
check('an accepted primary MAC stays', [1, [false, true], [false, true], 0],
  click(primaries, 'picked', accept));
finish();
NODEEOF
