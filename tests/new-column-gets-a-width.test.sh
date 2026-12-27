#!/bin/bash
#
# A column that is switched on has a readable width at once (#3802).
#
#   tests/new-column-gets-a-width.test.sh
#
# After the first sizing pass a table has a fixed layout and a pixel width on
# each <col>. A new column has no share of that layout, so it was measured at
# 0px and stayed there until a reload.
#
# $.fn.makeColumnsResizable and its helpers are lifted out of fog.common.js
# verbatim and run against a small model of a table. The model answers a
# measurement as a browser does: the <col> widths under a fixed layout, the
# content without one.
#
# Needs node. Skips rather than failing when it is absent, the same as the
# other node-driven tests here.
#
# Exit status 0 = pass, 1 = fail.

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
JSDIR="$HERE/../packages/web/management/js/fog"
COMMON="$JSDIR/fog.common.js"
HOSTEDIT="$JSDIR/host/fog.host.edit.js"

for f in "$COMMON" "$HOSTEDIT"; do
    [[ -f $f ]] || { echo "ERROR: $f not found" >&2; exit 1; }
done

command -v node >/dev/null 2>&1 || {
    echo "SKIP: node is not installed"
    exit 0
}

COMMON="$COMMON" HOSTEDIT="$HOSTEDIT" node <<'NODEEOF'
const fs = require('fs');
const common = fs.readFileSync(process.env.COMMON, 'utf8');
const hostEdit = fs.readFileSync(process.env.HOSTEDIT, 'utf8');

let failed = 0;
function check(ok, what) {
  if (!ok) {
    failed++;
  }
  console.log((ok ? 'ok: ' : 'FAIL: ') + what);
}

function lift(re, what) {
  const m = common.match(re);
  if (!m) {
    console.log('FAIL: ' + what + ' not found in fog.common.js');
    process.exit(1);
  }
  return m[0];
}
const source = [
  'fogTableKey', 'fogColKey', 'fogCurrentColWidths', 'fogRestoredColWidths',
  'fogSetCols', 'fogSeedColWidths', 'fogReleaseColWidths',
  'fogForgetHiddenColWidth',
].map((name) => lift(
  new RegExp('^function ' + name + '\\([^)]*\\) \\{[\\s\\S]*?\\n\\}', 'm'), name
)).concat(lift(
  /^\$\.fn\.makeColumnsResizable = function\(api\) \{[\s\S]*?\n\};/m,
  'makeColumnsResizable'
)).join('\n');

// Just enough of jQuery for the lifted code. A node is a plain object that
// answers find(), outerWidth() and is(':visible') itself.
class Q {
  constructor(nodes) { this.nodes = nodes; this.length = nodes.length;
    nodes.forEach((n, i) => { this[i] = n; }); }
  each(fn) { this.nodes.forEach((n, i) => fn.call(n, i, n)); return this; }
  map(fn) { return { get: () => this.nodes.map((n, i) => fn.call(n, i, n)) }; }
  eq(i) { return new Q(this.nodes.slice(i, i + 1)); }
  find(sel) { return new Q([].concat(...this.nodes.map((n) => n.find(sel)))); }
  attr(name) { return this.nodes[0].attrs[name]; }
  outerWidth() { return this.nodes[0].outerWidth(); }
  is(sel) { return this.nodes.some((n) => n.is(sel)); }
  hasClass(c) { return this.nodes.some((n) => n.classes.has(c)); }
  addClass(c) { return this.each(function() { this.classes.add(c); }); }
  removeClass(c) { return this.each(function() { this.classes.delete(c); }); }
  css(k, v) { return this.each(function() { this.style[k] = v; }); }
  remove() { return this; }
  appendTo() { return this; }
  on() { return this; }
}
function $(x) {
  if (x instanceof Q) {
    return x;
  }
  return new Q([typeof x === 'string' ? {} : x]);
}
$.fn = {};

/**
 * A table `total` px wide. `split` is a scrolling table: the rows are in one
 * table, the headings in another, and DataTables writes what it measures in
 * the rows into every <col> before it fires column-sizing.
 */
function model({ split, total, store }) {
  const log = [];
  const t = { visible: true, log, columns: [] };
  const newTable = () => ({
    classes: new Set(),
    attrs: { id: 'grid' },
    cols: [],
    is: () => t.visible,
    find(sel) {
      return sel === 'colgroup > col' ? this.cols : [];
    },
  });
  const body = newTable();
  const head = split ? newTable() : body;
  const tables = split ? [head, body] : [body];
  t.node = body;

  // What a browser reports for column i of `table`.
  function layout(table, i, need) {
    if (!t.visible) {
      return 0;
    }
    if (table.classes.has('fog-table-fixed')) {
      const px = table.cols.map((c) => parseFloat(c.style.width) || 0);
      const sum = px.reduce((a, b) => a + b, 0);
      const empty = px.filter((w) => !w).length;
      // Columns that do not fill the table stretch; too wide ones stay so.
      if (!empty) {
        return px[i] * Math.max(1, total / sum);
      }
      // Chrome reports a sliver, not 0, for a column that gets nothing.
      return px[i] || Math.max(0.015625, total - sum) / empty;
    }
    const px = table.cols.map((c, k) =>
      parseFloat(c.style.width) || need(t.columns[k]));
    return px[i] * total / px.reduce((a, b) => a + b, 0);
  }

  const env = new Function('$', 'fogTableParts', 'fogColWidthStore',
    source + '\nreturn { run: $.fn.makeColumnsResizable, release: fogReleaseColWidths, forget: fogForgetHiddenColWidth };');
  const parts = () => ({
    columns: t.columns.map((c) => ({ data: c.name })),
    visibleHead: new Q([head]),
    body: new Q([body]),
    tables: new Q(tables),
    headers: new Q(t.columns.map((c, i) => ({
      attrs: { 'data-dt-column': i },
      outerWidth() {
        const w = layout(head, i, (col) => (split ? col.title : col.content));
        log.push('measure ' + (head.classes.has('fog-table-fixed') ? 'fixed' : 'free'));
        return w;
      },
    }))),
    domIndex: t.columns.map((c, i) => i),
  });
  const { run, release, forget } = env($, parts, { grid: store });
  const api = {
    state: { save() {} },
    columns: {
      adjust() {
        if (split) {
          const seen = t.columns.map((c, i) => layout(body, i, (col) => col.content));
          tables.forEach((x) => x.cols.forEach((c, i) => {
            c.style.width = seen[i] + 'px';
          }));
        }
        run.call(new Q([body]), api);
      },
    },
  };
  t.show = (name, title, content) => {
    t.columns.push({ name, title, content });
    tables.forEach((x) => x.cols.push({ style: { width: '' } }));
  };
  // DataTables detaches the <col> of a hidden column and puts it back as it was.
  t.hideLast = () => {
    const column = t.columns.length - 1;
    const kept = tables.map((x) => x.cols.pop());
    const def = t.columns.pop();
    forget({ aoColumns: { [column]: { colEl: [kept[tables.length - 1]] } } }, column, false);
    t.adjust();
    return () => {
      t.columns.push(def);
      // The header table gets a copy of the <col> of the rows.
      const width = kept[tables.length - 1].style.width;
      tables.forEach((x) => x.cols.push({ style: { width } }));
      t.adjust();
    };
  };
  t.adjust = () => { log.length = 0; api.columns.adjust(); };
  // What fogAdjustAllTables() does when a tab is shown.
  t.showTab = () => { t.visible = true; release(body); t.adjust(); };
  t.withoutApi = () => { log.length = 0; run.call(new Q([body])); };
  t.widths = () => body.cols.map((c) => Math.round(parseFloat(c.style.width) || 0));
  t.headWidths = () => head.cols.map((c) => Math.round(parseFloat(c.style.width) || 0));
  t.fixed = () => tables.every((x) => x.classes.has('fog-table-fixed'));
  t.show('name', 40, 300);
  t.show('version', 60, 100);
  t.show('state', 50, 200);
  return t;
}
const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);

for (const split of [false, true]) {
  const kind = split ? 'scrolling table: ' : 'paged table: ';

  let t = model({ split, total: 1200 });
  t.adjust();
  check(same(t.widths(), [600, 200, 400]), kind + 'first pass measures the content, got ' + t.widths());

  // Every <col> has a width: nothing is measured again without the layout.
  t.columns[0].content = 900;
  t.adjust();
  check(
    same(t.widths(), [600, 200, 400]) && !t.log.includes('measure free'),
    kind + 'a pass with no new column keeps the widths, got ' + t.widths()
  );
  t.columns[0].content = 300;

  t.show('model', 90, 600);
  t.adjust();
  check(
    same(t.widths(), [300, 100, 200, 600]),
    kind + 'a new column gets its measured width, got ' + t.widths()
  );
  check(same(t.widths(), t.headWidths()), kind + 'the header and the rows agree');
  check(
    t.log.length > 0 && !t.log.includes('measure fixed'),
    kind + 'the reset comes before the measurement'
  );
  check(t.fixed(), kind + 'the fixed layout is on again');

  // Hand-set widths come back; the new column has none and keeps its own.
  t = model({ split, total: 1200, store: { name: 0.25, version: 0.25, state: 0.5 } });
  t.adjust();
  check(same(t.widths(), [300, 300, 600]), kind + 'hand-set widths apply, got ' + t.widths());
  t.show('model', 90, 600);
  t.adjust();
  check(
    same(t.widths(), [150, 150, 300, 600]),
    kind + 'a new column beside hand-set widths gets its measured width, got ' + t.widths()
  );
  t.adjust();
  t.adjust();
  check(
    same(t.widths(), [150, 150, 300, 600]),
    kind + 'later passes do not shrink the new column, got ' + t.widths()
  );

  // Off and on again: the table stays inside its container.
  const showAgain = t.hideLast();
  showAgain();
  check(
    same(t.widths(), [150, 150, 300, 600]),
    kind + 'a column switched off and on does not widen the table, got ' + t.widths()
  );

  // A tab that is not visible measures 0: no reset until it is shown.
  t = model({ split, total: 1200 });
  t.adjust();
  t.show('model', 90, 600);
  t.visible = false;
  t.adjust();
  check(t.fixed(), kind + 'a hidden table keeps its layout');
  if (!split) {
    // On a scrolling table DataTables itself writes 0px while it is hidden.
    check(same(t.widths(), [600, 200, 400, 0]), kind + 'a hidden table keeps its widths');
  }
  t.showTab();
  check(same(t.widths(), [300, 100, 200, 600]), kind + 'shown again, it measures, got ' + t.widths());
}

// The API argument is optional.
const plain = model({ split: false, total: 1200 });
plain.withoutApi();
plain.show('model', 90, 600);
plain.withoutApi();
check(same(plain.widths(), [300, 100, 200, 600]), 'without an API it measures too, got ' + plain.widths());

check(
  /table\.on\('column-visibility\.dt', function\(e, settings, column, visible\) \{\s*fogForgetHiddenColWidth\(settings, column, visible\);/.test(common),
  'registerTable() clears the width of a column that is switched off'
);
check(!/console\.log/.test(hostEdit), 'fog.host.edit.js does not log to the console');

process.exit(failed ? 1 : 0);
NODEEOF
