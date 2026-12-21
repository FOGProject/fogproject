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
 * - fogGuardScrollerRowHeight() keeps the row height from real rows while the
 *   table shows none, so a resize during an empty search does not take the
 *   33 px "No matching records" row;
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
    '#fogMemoizeResponsiveMeasure\(\);\s*fogGuardScrollerRowHeight\(\);#',
    $js
)) {
    $fails[] = 'registerTable() does not install fogGuardScrollerRowHeight()';
}

$guard = fogTestBody($js, 'fogGuardScrollerRowHeight()');
if ($guard === null) {
    $fails[] = 'fogGuardScrollerRowHeight() is gone: a resize during an empty '
        . 'search takes the 33 px "No matching records" row height';
} elseif (!preg_match(
    '#empty = !this\.s\.dt\.aiDisplay\.length;\s*'
    . 'if \(empty && this\.s\._fogRowHeight\) \{\s*this\.s\.autoHeight = false;\s*\}\s*'
    . 'try \{\s*return original\.apply\(this, arguments\);\s*\} finally \{\s*'
    . 'this\.s\.autoHeight = auto;\s*if \(!empty\) \{\s*'
    . 'this\.s\._fogRowHeight = this\.s\.heights\.row;#s',
    $guard
)) {
    $fails[] = 'fogGuardScrollerRowHeight() does not skip the row height while '
        . 'the table is empty, or does not restore autoHeight afterward';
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
