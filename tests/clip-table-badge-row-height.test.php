<?php
/**
 * A badge in a .fog-table-clip grid must not make its row taller (#3215).
 *
 * A badge is inline-block text smaller than the cell. On the baseline its
 * padding stretches the 21 px line box by 0.17 px, so a row is 33.17 px. The
 * DataTables Scroller counts whole pixels (33): the scroll body falls short
 * of the rows and the last row is clipped. A row with no badge stays 33 px, so
 * a mixed grid also has rows of two heights. The rule that keeps the badge in
 * the line box lives in the .fog-table-clip block of fog-default-ui.scss and
 * is compiled into fog-default-ui.min.css.
 *
 * Usage: php tests/clip-table-badge-row-height.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$dir = dirname(__DIR__) . '/packages/web/management/css/';
$scss = file_get_contents($dir . 'fog-default-ui.scss');
$min = file_get_contents($dir . 'fog-default-ui.min.css');
$fail = 0;
$check = function ($ok, $what) use (&$fail) {
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
    if (!$ok) {
        $fail = 1;
    }
};

// The .fog-table-clip block, up to the next top-level rule.
$block = '';
if (preg_match('/\n\.fog-table-clip \{(.*?)\n\}\n/s', $scss, $m)) {
    $block = $m[1];
}
$check('' !== $block, 'scss has a .fog-table-clip block');
$check(
    1 === preg_match('/td \.badge \{[^}]*vertical-align:\s*top;/s', $block),
    'a badge in a clipped table is top-aligned, inside the line box'
);
$check(
    1 === preg_match('/td \.badge \{[^}]*margin-top:\s*0?\.15em;/s', $block),
    'the top-aligned badge is centered by a margin-top'
);
$check(
    false !== strpos($min, '.fog-table-clip td .badge{margin-top:.15em;vertical-align:top}'),
    'the compiled fog-default-ui.min.css carries the rule'
);

// The details row of folded columns wraps instead of clipping, and the scroll
// box grows to hold it. `tbody` is what beats the vendored nowrap rule.
$check(
    1 === preg_match(
        '/tbody tr\.child > td \{\s*overflow: visible;\s*text-overflow: clip;'
        . '\s*white-space: normal;\s*overflow-wrap: anywhere;\s*\}/',
        $block
    ),
    'the details row of a clipped table wraps, with no ellipsis'
);
$check(
    false !== strpos(
        $min,
        '.fog-table-clip tbody tr.child>td{overflow:visible;text-overflow:clip;'
        . 'white-space:normal;overflow-wrap:anywhere}'
    ),
    'the compiled stylesheet wraps the details row'
);
$check(
    1 === preg_match(
        '/\ndiv\.dts div\.dt-scroll-body:has\(tr\.child\) \{\s*'
        . '> table \{\s*position: relative !important;\s*\}\s*'
        . '> table \+ div \{\s*position: absolute !important;\s*\}\s*\}/',
        $scss
    ),
    'an open details row sets the height of the scroll box'
);
$check(
    false !== strpos(
        $min,
        'div.dts div.dt-scroll-body:has(tr.child)>table{position:relative !important}'
        . 'div.dts div.dt-scroll-body:has(tr.child)>table+div{position:absolute !important}'
    ),
    'the compiled stylesheet sizes the box to the details row'
);
exit($fail);
