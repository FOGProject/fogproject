#!/bin/sh
# The browser half of the optional host asset columns: a hidden column stays a
# choice of the Filter panel, and a visibility change redraws the right page.
command -v node >/dev/null 2>&1 || { echo "SKIP: node not found"; exit 0; }
cd "$(dirname "$0")/.." || exit 1

node - "${1:-packages/web/management/js/fog/fog.common.js}" <<'NODEEOF'
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(process.argv[2], 'utf8');
const start = source.indexOf('function fogHostAssetColumns(table, opts) {');
assert.notEqual(start, -1);
const code = source.slice(start, source.indexOf('\n}', start) + 2);

const shown = {name: true, hardwareModel: false, otherTag1: false};
const data = Object.keys(shown);
let search = '';
let draws = [];
const handlers = {};
const headers = ['hardwareModel', 'otherTag1'].map(key => ({key}));
const wrap = list => ({
  length: list.length,
  each: fn => list.forEach((item, i) => fn.call(item, i, item)),
  map: fn => wrap(list.map((item, i) => fn.call(item, i, item))),
  get: () => list
});
const $ = item => ({attr: name => name === 'data-host-asset' ? item.key : undefined, text: () => item.key});
$.fn = {dataTable: {
  render: {text: () => null},
  Api: function() {
    return {
      column: i => ({visible: () => shown[data[i]], dataSrc: () => data[i]}),
      search: () => search,
      draw: reset => draws.push(reset)
    };
  }
}};
const order = [];
const table = {
  find: () => wrap(headers),
  off() { return this; },
  on(name, fn) { order.push(name); handlers[name.split('.')[0]] = fn; return this; }
};
const opts = {columns: [{data: 'name'}]};
vm.runInNewContext(code + '\nfogHostAssetColumns(table, opts);', {$, table, opts});

// A hidden column is missing from the server's map. It must be there for the
// Filter panel, and what the server did send stays.
const json = {_searchtypes: {name: 'string', otherTag1: false}};
handlers.xhr(null, {}, json);
assert.deepEqual(json._searchtypes, {name: 'string', otherTag1: false, hardwareModel: 'string'});
handlers.xhr(null, {}, null);
const untyped = {data: []};
handlers.xhr(null, {}, untyped);
assert.deepEqual(untyped, {data: []});

// The global search skips a hidden column.
const request = {columns: data.map(key => ({data: key}))};
handlers.preXhr(null, {}, request);
assert.deepEqual(request.columns.map(column => column.globalSearch), [undefined, false, false]);

// With a search the row count can change, so the grid returns to page one.
handlers['column-visibility'](null, {}, 0);
assert.deepEqual(draws, []);
handlers['column-visibility'](null, {}, 1);
search = 'INV';
handlers['column-visibility'](null, {}, 1);
assert.deepEqual(draws, [false, true]);

// The types must be complete before registerTable() reads them.
const register = source.slice(source.indexOf('$.fn.registerTable = function(onSelect, opts) {'));
assert.ok(register.indexOf('fogHostAssetColumns($(this), opts);') < register.indexOf("on('xhr.dt.fogsb'"));
console.log('PASS: hidden host asset columns stay filterable');
NODEEOF
