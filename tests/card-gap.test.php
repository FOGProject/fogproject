<?php
/**
 * Two cards, one under the other, always have the same gap (#3840).
 *
 * The gap is one sibling rule. A card inside a form, a row or a wrapper div,
 * or behind a modal, is not a sibling of the card next to it, so each of those
 * shapes needs its own selector.
 *
 * As in card-header-description.test.php, this pins the pair: the SCSS is the
 * source, the .min.css is what a browser loads, and nothing compiles one from
 * the other.
 *
 * Usage: php tests/card-gap.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('card-gap');

$t = new FogChecks();
$css = dirname(__DIR__) . '/packages/web/management/css';

$scss = (string)file_get_contents($css . '/fog-default-ui.scss');
$min = (string)file_get_contents($css . '/fog-default-ui.min.css');

$selectors = [
    '.card + .card',
    '.card + form:has(> .card)',
    'form:has(> .card) + .card',
    'form:has(> .card) + form:has(> .card)',
    '.row:has(> [class*="col"] > .card) + .card',
    '.row:has(> [class*="col"] > .card) + form:has(> .card)',
    '.row:has(> [class*="col"] > .card) ~ .row:has(> [class*="col"] > .card)',
    '.card + div:has(> .card)',
    '.row:has(> [class*="col"] > .card) + p + .card',
    '.card ~ .modal + .card'
];

// The selector list of the rule, without the comments between its lines.
$list = [];
if (preg_match(
    '#^  \.card \+ \.card[,\s][^{]*\{\s*margin-top:\s*1rem;\s*\}#m',
    preg_replace('#^\s*//.*$#m', '', $scss),
    $m
)) {
    $list = array_map(
        'trim',
        explode(',', substr($m[0], 0, strpos($m[0], '{')))
    );
}

// The compiled rule: one selector list, each selector inside .app-main.
$compiled = [];
if (preg_match(
    '#\}(\.app-main \.card\+\.card[,{][^{}]*?)\{?margin-top:1rem\}#',
    $min,
    $m
)) {
    $compiled = explode(',', rtrim($m[1], '{'));
}

foreach ($selectors as $selector) {
    $t->check(
        'the SCSS rule holds ' . $selector,
        in_array($selector, $list, true)
    );
    // Dart Sass drops the spaces around + ~ > and the quotes in [class*=col].
    $short = preg_replace('#\s*([+~>])\s*#', '$1', $selector);
    $short = str_replace('"col"', 'col', $short);
    $t->check(
        'the minified rule holds ' . $selector,
        in_array('.app-main ' . $short, $compiled, true)
    );
}

$t->finish();
