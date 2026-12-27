#!/bin/bash
# Exercise registerTable through the DataTables initialization boundary.
set -eu
cd "$(dirname "$0")/.."

if ! command -v node >/dev/null 2>&1; then
    echo 'SKIP: node is not installed'
    exit 0
fi

node - "${1:-packages/web/management/js/fog/fog.common.js}" <<'NODEEOF'
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(process.argv[2], 'utf8');

function extract(signature, end) {
  const start = source.indexOf(signature);
  assert.notEqual(start, -1, signature);
  const finish = source.indexOf(end, start);
  assert.notEqual(finish, -1, end);
  return source.slice(start, finish + end.length);
}

function init(mode, length, {server, local, failed, reset, tableOptions} = {}) {
  const initialized = Symbol('DataTables initialized');
  const settings = {sTableId: 'dataTable'};
  let saved, restored, initializedOptions, copied = false, dropped = false;
  const values = {'#scrollMode': mode, '#pageLength': length};
  const $ = target => ({
    find: () => ({map: () => ({get: () => []})}),
    val: () => values[target],
    addClass() { return this; },
    off() { return this; },
    on() { return this; },
    DataTable(options) {
      initializedOptions = options;
      assert.equal(options.stateLoadCallback(settings, value => { restored = value; }), undefined);
      throw initialized;
    }
  });
  $.fn = {};
  $.fogDefaults = (options, defaults) => ({...defaults, ...options});
  $.extend = (_, target, value) => Object.assign(target, JSON.parse(JSON.stringify(value)));
  const sandbox = vm.createContext({
    $, searchBuilderButton: {}, savedFiltersButton: {}, columnSearchButton: {},
    fogMemoizeResponsiveMeasure() {}, fogGuardScrollerRowHeight() {}, fogHoldEarlyDraw() {},
    fogDescriptionColumns: () => [], fogKeptDescriptionColumns: () => [],
    fogStateKey: () => 'dt.image.list.dataTable',
    fogOrderKeys: () => [['name', 'desc']], fogColWidthStore: {},
    fogShowKeptDescriptionState: (_, value) => value,
    fogHideDescriptionState: (_, value) => value,
    fogPrefFetch: (_, callback) => (failed
      ? callback({status: 500}, '')
      : callback(null, server ? JSON.stringify(server) : '')),
    fogPrefStore: (_, value) => { saved = JSON.parse(value); },
    window: {
      fogLayoutsReset: reset,
      localStorage: {
        getItem: () => local ? JSON.stringify(local) : null,
        setItem() { copied = true; },
        removeItem() { dropped = true; }
      }
    }
  });
  vm.runInContext(extract('function fogStripVolatileState(state) {', '\n}') + '\n' +
    extract('function fogHostAssetColumns(table, opts) {', '\n}') + '\n' +
    extract('$.fn.registerTable = function(onSelect, opts) {', '\n};'), sandbox);
  assert.throws(() => $.fn.registerTable(null, tableOptions), caught => caught === initialized);
  return {
    options: initializedOptions,
    restored,
    dropped,
    copied: () => copied,
    save(state) {
      initializedOptions.stateSaveCallback(settings, {...state});
      return saved;
    }
  };
}

const state = {time: Date.now(), length: 10, start: 20, order: [[0, 'desc']],
  columns: [{visible: false}], scroller: {topRow: 20}};
const saved = init('paged', '25').save(state);

function checkReset(table, expectedLength) {
  assert.equal(table.options.pageLength, expectedLength);
  for (const key of ['length', 'start', 'scroller']) {
    assert.equal(table.restored[key], undefined, `discard the previous ${key}`);
  }
  assert.equal(JSON.stringify(table.restored.columns), JSON.stringify(state.columns));
  assert.equal(JSON.stringify(table.restored.order), JSON.stringify(state.order));
  assert.equal(table.restored.time, state.time);
}

checkReset(init('paged', '50', {server: saved}), 50);
checkReset(init('paged', '50', {local: saved, failed: true}), 50);
checkReset(init('paged', '50', {server: state}), 50);
checkReset(init('infinite', '25', {server: saved}), 25);

const scrolling = init('infinite', '25');
assert.equal(scrolling.options.scroller, true);
assert.equal(scrolling.options.lengthChange, false);
const paged = init('paged', '25', {server: scrolling.save(state)});
assert.ok(!paged.options.scroller);
assert.equal(paged.options.lengthChange, true);
checkReset(paged, 25);
assert.equal(init('paged', '25', {server: saved}).restored.length, 10);
assert.equal(init('paged', '25', {local: saved, failed: true}).restored.start, 20);
// #3975: the copy in the browser counts only when the request fails. An empty
// answer is a reset, and the copy goes too.
const wasReset = init('paged', '25', {local: saved});
assert.equal(wasReset.restored, null, 'an empty answer restores nothing');
assert.equal(wasReset.dropped, true, 'an empty answer removes the copy in the browser');
assert.equal(init('paged', '25', {local: saved, failed: true}).dropped, false, 'a failed request keeps the copy');
// After a reset no table stores its layout, in neither place.
const frozen = init('paged', '25', {reset: true});
assert.equal(frozen.save(state), undefined);
assert.equal(frozen.copied(), false);
assert.equal(init('paged', '-1').options.pageLength, -1);
assert.equal(init('infinite', '-1').options.pageLength, 50);
assert.equal(init('infinite', '25', {tableOptions: {scroller: false}}).options.scroller, false);
assert.ok(!init('infinite', '25', {tableOptions: {rowGroup: {dataSrc: 0}}}).options.scroller);
console.log('PASS: grid paging follows current settings and keeps compatible saved layouts');
NODEEOF
