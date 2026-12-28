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
const body = {};
function Scroller() {}
Scroller.prototype.measure = function() {
  seen = this.s.autoHeight;
  if (fail) { throw new Error('measure'); }
};
// The info line: Scroller's two ways to the first row, after a jump and after
// small steps.
let shown, boom = false, details = [];
const box = { scrollTop: 0, getBoundingClientRect: () => ({ top: 50 }) };
Scroller.prototype._info = function() {
  const s = this.s;
  shown = {
    last: s.lastScrollTop, float: s.topRowFloat,
    first: Math.floor(s.scrollType === 'jump' ? s.topRowFloat
      : s.baseRowTop + (s.lastScrollTop - s.baseScrollTop) / s.heights.row) + 1,
  };
  if (boom) { throw new Error('info'); }
};
const $ = (node) => ({
  // Only the own rows of this body count, so only children() answers.
  children: (sel) => {
    const own = node === body && sel === 'tr.child';
    return {
      length: own ? Math.max(childRows, details.length) : 0,
      each: (fn) => (own ? details : []).forEach(([top, height]) => fn.call({
        getBoundingClientRect: () => ({ top: 50 + top - box.scrollTop, height }),
      })),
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

// [case, details rows as [top, height], scroll position, first row]
childRows = 0;
const cases = [
  ['no details row', [], 330, 11],
  ['inside the details of the first row', [[33, 594]], 330, 1],
  ['at the end, inside the details of the first row', [[33, 594]], 424, 1],
  ['inside the details of a middle row', [[66, 594]], 330, 2],
  ['inside the details of the last row', [[99, 594]], 407, 3],
  ['at the end, inside the details of the last row', [[99, 594]], 446, 3],
  ['below the details', [[33, 105]], 492, 12],
  ['above the details', [[297, 105]], 66, 3],
  ['at the top', [[33, 594]], 0, 1],
  ['below one details row, inside another', [[33, 105], [204, 105]], 250, 3],
];
for (const scrollType of ['jump', 'cont']) {
  for (const [name, rows, st, first] of cases) {
    // A base row that is a fraction, as Scroller has after some scrolls.
    for (const baseScrollTop of [0, 160]) {
      details = rows;
      box.scrollTop = st;
      s = make();
      Object.assign(s.s, { scrollType, lastScrollTop: st, topRowFloat: st / 33,
        baseScrollTop, baseRowTop: baseScrollTop / 33 });
      s.dom = { scroller: box };
      s._info();
      const where = `${scrollType}, ${name}, base ${baseScrollTop}: `;
      check(shown.first === first, where + `first row ${shown.first}, not ${first}`);
      check(s.s.lastScrollTop === st && s.s.topRowFloat === st / 33, where + 'not restored');
      if (!rows.length) {
        check(shown.last === st && shown.float === st / 33, where + 'the values were changed');
      }
    }
  }
}
details = [[33, 594]];
box.scrollTop = 330;
s = make();
Object.assign(s.s, { scrollType: 'jump', lastScrollTop: 330, topRowFloat: 10,
  baseScrollTop: 0, baseRowTop: 0 });
s.dom = { scroller: box };
boom = true;
try { s._info(); } catch (e) {}
check(s.s.lastScrollTop === 330 && s.s.topRowFloat === 10, 'not restored when _info throws');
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
