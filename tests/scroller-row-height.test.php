<?php
/**
 * A Scroller grid's body must follow the height of its real rows (#3210).
 *
 * Scroller sizes the scroll body from the row height times the record count,
 * and writes that only during a draw. Each failure below is silent: the grid
 * renders, and only the last row is cut off, or a server-side grid makes an
 * extra request. So each piece is pinned as its own check:
 *
 * - fogMeasureScroller() decides "stale" from heights.virtual, which is not
 *   capped. A compare on the body height alone sees no change past the
 *   1,000,000 px cap (30,303 rows of 33 px);
 * - on a server-side grid it calls Scroller's own _scrollForce() and asks for
 *   no draw, because a server-side draw is a full request;
 * - fogSizeScroller() redraws through fogMeasureScroller(), not a bare
 *   measure(false), which leaves the old body height in place;
 * - registerTable() waits for the first draw with rows (an empty grid gets
 *   its first rows from an Add) and installs the row-height guard;
 * - fogGuardScroller() keeps the row height from real rows while the
 *   table shows none, so a resize during an empty search does not take the
 *   33 px "No matching records" row. It keeps it while a details row is open
 *   too, or the scroll range becomes rows x the height of the details. That
 *   part runs the function in node, and is skipped without node. The same
 *   function takes the details height out of the position the info line
 *   reads, run in node too;
 * - the Responsive memo does not cache a measurement taken in a hidden tab.
 *
 * Usage: php tests/scroller-row-height.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$root = dirname(__DIR__);
$js = file_get_contents(
    $root . '/packages/web/management/js/fog/fog.common.js'
);

$fails = [];

// Isolate each function body, so a check cannot be met by similar code
// somewhere else in the file.
function fogTestBody($js, $signature)
{
    if (!preg_match(
        '#function ' . preg_quote($signature, '#') . '\s*\{(.*?)\n\}\n#s',
        $js,
        $m
    )) {
        return null;
    }
    return $m[1];
}

$measure = fogTestBody($js, 'fogMeasureScroller(dt)');
if ($measure === null) {
    $fails[] = 'fogMeasureScroller() is gone: a measure(false) leaves the '
        . 'body at the height of the old row';
} else {
    if (!preg_match(
        '#virtual = heights\.row \* dt\.page\.info\(\)\.recordsDisplay;\s*'
        . 'if \(Math\.abs\(\(heights\.virtual \|\| 0\) - virtual\) <= 0\.5\) \{\s*'
        . 'return false;#s',
        $measure
    )) {
        $fails[] = 'fogMeasureScroller() does not compare heights.virtual with '
            . 'row height * records: a body-height compare sees no change past '
            . 'the 1,000,000 px cap';
    }
    if (!preg_match(
        '#if \(settings\.oFeatures\.bServerSide\) \{.*?'
        . 'scroller\._scrollForce\(\);.*?return false;\s*\}#s',
        $measure
    )) {
        $fails[] = 'a server-side grid does not go through _scrollForce() '
            . 'without a draw: the draw is a full request';
    }
    if (!preg_match('#dt\.rows\(\)\.count\(\)#', $measure)) {
        $fails[] = 'fogMeasureScroller() does not require rows: an empty grid '
            . 'would redraw for its own "No data" row';
    }
}

$size = fogTestBody($js, 'fogSizeScroller(dt, release)');
if ($size === null || !preg_match(
    '#if \(fogMeasureScroller\(dt\)\) \{\s*dt\.draw\(false\);#',
    $size
)) {
    $fails[] = 'fogSizeScroller() does not redraw through fogMeasureScroller(): '
        . 'the tab-shown pass leaves a hidden grid with the old body height';
}

if (!preg_match(
    '#table\.on\(\'draw\.dt\.fogRowHeight\', function\(\) \{\s*'
    . 'if \(!table\.rows\(\)\.count\(\)\) \{\s*return;\s*\}\s*'
    . 'table\.off\(\'draw\.dt\.fogRowHeight\'\);#s',
    $js
)) {
    $fails[] = 'registerTable() does not wait for the first draw with rows: '
        . 'an empty grid that gets rows from an Add keeps the "No data" row height';
}

if (!preg_match(
    '#fogMemoizeResponsiveMeasure\(\);\s*fogGuardScroller\(\);#',
    $js
)) {
    $fails[] = 'registerTable() does not install fogGuardScroller()';
}

$guard = fogTestBody($js, 'fogGuardScroller()');
if ($guard === null) {
    $fails[] = 'fogGuardScroller() is gone: a resize during an empty '
        . 'search takes the 33 px "No matching records" row height';
} elseif (!preg_match(
    '#empty = !this\.s\.dt\.aiDisplay\.length,.*?'
    . 'if \(\(empty \|\| open\) && this\.s\._fogRowHeight\) \{\s*this\.s\.autoHeight = false;\s*\}\s*'
    . 'try \{\s*return original\.apply\(this, arguments\);\s*\} finally \{\s*'
    . 'this\.s\.autoHeight = auto;\s*if \(!empty\) \{\s*'
    . 'this\.s\._fogRowHeight = this\.s\.heights\.row;#s',
    $guard
)) {
    $fails[] = 'fogGuardScroller() does not skip the row height while '
        . 'the table is empty, or does not restore autoHeight afterward';
}

// Run the guard itself: what matters is the value of autoHeight while
// Scroller's own measure() runs, and after it.
$harness = <<<'JS'
const m = SOURCE.match(/^function (fogGuardScroller(?:RowHeight)?)\(\) \{[\s\S]*?\n\}/m);
let childRows = 0, seen, fail = false;
const body = { get children() { return drawn; } };
function Scroller() {}
Scroller.prototype.measure = function() {
  seen = this.s.autoHeight;
  if (fail) { throw new Error('measure'); }
};
// The info line: Scroller's two ways to the first row, after a jump and after
// small steps.
let shown, boom = false, drawn = [];
const box = {
  scrollTop: 0,
  getBoundingClientRect: () => ({ top: 50, bottom: 312 }),
};
// The drawn rows of this body: `count` rows of 33 px, the table `tableTop` px
// down the scroll range, and details rows as [after which drawn row, height].
const draw = (count, tableTop, details) => {
  const rows = [];
  let y = tableTop;
  const add = (child, height) => {
    const top = y;
    y += height;
    rows.push({
      classList: { contains: (c) => child && c === 'child' },
      getBoundingClientRect: () => ({
        top: 50 + top - box.scrollTop,
        bottom: 50 + top + height - box.scrollTop,
        height,
      }),
    });
  };
  for (let i = 0; i < count; i++) {
    add(false, 33);
    details.filter(([after]) => after === i).forEach(([, height]) => add(true, height));
  }
  return rows;
};
Scroller.prototype._info = function() {
  const s = this.s;
  shown = {
    last: s.lastScrollTop, float: s.topRowFloat,
    first: Math.floor(s.scrollType === 'jump' ? s.topRowFloat
      : s.baseRowTop + (s.lastScrollTop - s.baseScrollTop) / s.heights.row) + 1,
  };
  if (boom) { throw new Error('info'); }
};
// The details rows of this body only, as jQuery gives them.
const $ = (node) => ({
  children: (sel) => {
    const own = node === body && sel === 'tr.child';
    const rows = own ? drawn.filter((row) => row.classList.contains('child')) : [];
    return {
      length: own ? Math.max(childRows, rows.length) : 0,
      each: (fn) => rows.forEach((row) => fn.call(row)),
    };
  },
});
$.fn = { dataTable: { Scroller } };
new Function('$', m[0] + '\n' + m[1] + '();')($);
const make = () => Object.assign(new Scroller(), {
  s: { autoHeight: true, heights: { row: 33 }, dt: { aiDisplay: [0, 1], nTBody: body } },
});
const out = [];
const check = (ok, what) => { if (!ok) { out.push(what); } };
let s = make();
s.measure(false);
check(seen === true, 'with no details row, the row height is not measured');
childRows = 1;
s.measure(false);
check(seen === false, 'with a details row open, the row height is measured');
check(s.s.autoHeight === true, 'autoHeight is not restored after the measure');
fail = true;
try { s.measure(false); } catch (e) {}
check(seen === false && s.s.autoHeight === true, 'autoHeight is not restored when measure throws');
fail = false;
s = make();
s.measure(false);
check(seen === true, 'a table with no row height yet is not measured');

// [case, first drawn row, drawn rows, table top, details, scroll, first row]
childRows = 0;
const cases = [
  ['inside the details of the first row', 0, 3, 0, [[0, 594]], 330, 1],
  ['at the end, inside the details of the first row', 0, 3, 0, [[0, 594]], 424, 1],
  ['inside the details of a middle row', 0, 3, 0, [[1, 594]], 330, 2],
  ['inside the details of the last row', 0, 3, 0, [[2, 594]], 407, 3],
  ['at the end, inside the details of the last row', 0, 3, 0, [[2, 594]], 446, 3],
  ['below the details', 0, 19, 0, [[0, 105]], 492, 12],
  ['above the details', 0, 19, 0, [[8, 105]], 66, 3],
  ['at the top', 0, 3, 0, [[0, 594]], 0, 1],
  ['below one details row, inside another', 0, 6, 0, [[0, 105], [2, 105]], 250, 3],
  // The last window of a long list after a redraw: rows 5 to 19 drawn, and
  // Scroller has moved the table up by the height of the details (132 - 105).
  ['a later window with the table moved up', 4, 15, 27, [[10, 105]], 510, 16],
];
const set = (scrollType, start, st, baseScrollTop) => {
  box.scrollTop = st;
  s = make();
  s.s.dt._iDisplayStart = start;
  // A base row that is a fraction, as Scroller has after some scrolls.
  Object.assign(s.s, { scrollType, lastScrollTop: st, topRowFloat: st / 33,
    baseScrollTop, baseRowTop: baseScrollTop / 33 });
  s.dom = { scroller: box };
};
const untouched = (st) => shown.last === st && shown.float === st / 33;
const restored = (st) => s.s.lastScrollTop === st && s.s.topRowFloat === st / 33;
for (const scrollType of ['jump', 'cont']) {
  for (const [name, start, count, tableTop, details, st, first] of cases) {
    for (const baseScrollTop of [0, 160]) {
      drawn = draw(count, tableTop, details);
      set(scrollType, start, st, baseScrollTop);
      s._info();
      const where = `${scrollType}, ${name}, base ${baseScrollTop}: `;
      check(shown.first === first, where + `first row ${shown.first}, not ${first}`);
      check(restored(st), where + 'not restored');
    }
  }
  drawn = draw(19, 0, []);
  set(scrollType, 0, 330, 0);
  s._info();
  check(untouched(330), scrollType + ', no details row: the values were changed');
  drawn = draw(10, 0, [[0, 105]]);
  set(scrollType, 0, 2000, 0);
  s._info();
  check(untouched(2000), scrollType + ', no drawn row in view: the values were changed');
}
drawn = draw(3, 0, [[0, 594]]);
set('jump', 0, 330, 0);
boom = true;
try { s._info(); } catch (e) {}
check(restored(330), 'not restored when _info throws');
process.stdout.write(out.join('\n'));
JS;
$node = trim((string)shell_exec('command -v node'));
if ('' === $node) {
    echo "SKIP: node is not installed, the guard was not run\n";
} else {
    $proc = proc_open(
        [$node],
        [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
        $pipes
    );
    fwrite($pipes[0], 'const SOURCE = ' . json_encode($js) . ";\n" . $harness);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    if (0 !== proc_close($proc) || '' !== $out) {
        $fails[] = 'fogGuardScroller() run in node: ' . $out;
    }
}

if (!preg_match(
    '#if \(!node\.offsetWidth\) \{\s*this\._fogSignature = null;\s*'
    . 'return original\.apply\(this, arguments\);#s',
    $js
)) {
    $fails[] = 'the Responsive memo caches a hidden-tab measurement: every '
        . 'column is 0 px there, and no column folds after the tab is shown';
}

if ($fails) {
    fwrite(STDERR, "FAIL\n");
    foreach ($fails as $f) {
        fwrite(STDERR, '  - ' . $f . "\n");
    }
    exit(1);
}

echo "PASS: Scroller grids re-measure the row height and keep it while empty\n";
exit(0);
