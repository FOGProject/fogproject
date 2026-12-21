<?php
/**
 * A card's action row pins to the bottom of the window while the card's end
 * is below the fold.
 *
 * The behavior is CSS (position: sticky) plus a small observer in
 * fog.common.js that marks a pinned row. Four parts make it work, and each one
 * fails silently when it is lost, so each one is pinned here against the
 * stylesheet that ships (the compiled fog-default-ui.min.css, not the .scss):
 *
 *  - AdminLTE gives main.app-main `overflow: auto` in layout-fixed mode. An
 *    overflow:auto ancestor is a scroll container, and sticky pins to the
 *    nearest one, which never moves here. Without the override every rule
 *    below does nothing, and nothing errors.
 *  - the sticky rule itself, on the footer and on .btn-actionbox.
 *  - a row with an open modal in it drops to static AND z-index:auto. A card
 *    is a flex container, so a static flex item with a z-index is still a
 *    stacking context: the modal is painted under the backdrop and its
 *    buttons cannot be clicked (measured on Host -> Reset Encryption Data).
 *  - the actionbox contains its floated buttons (flow-root). Without it the
 *    box is 0px tall and its buttons hang below the window when it pins.
 *
 * Usage: php tests/sticky-card-actions.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$root = dirname(__DIR__);
$css = file_get_contents(
    $root . '/packages/web/management/css/fog-default-ui.min.css'
);
$js = file_get_contents(
    $root . '/packages/web/management/js/fog/fog.common.js'
);

$fails = [];

// Every rule body for a selector list that contains $needle.
$rules = function ($needle) use ($css) {
    $out = [];
    if (preg_match_all('#([^{}]+)\{([^{}]*)\}#', $css, $m, PREG_SET_ORDER)) {
        foreach ($m as $rule) {
            if (false !== strpos($rule[1], $needle)) {
                $out[] = $rule[2];
            }
        }
    }
    return implode(';', $out);
};

$main = $rules('.layout-fixed[class*=sidebar-expand] .app-main');
if (!preg_match('#overflow:visible#', $main)) {
    $fails[] = 'main.app-main keeps AdminLTE\'s overflow:auto in layout-fixed '
        . 'mode: every sticky rule pins to main, which never scrolls';
}

$footer = '.app-main .card:not(.modal .card)>.card-footer:has(>:not(.modal))';
$sticky = $rules($footer);
if (!preg_match('#position:sticky#', $sticky)
    || !preg_match('#bottom:0#', $sticky)
) {
    $fails[] = 'the card footer is no longer position:sticky; bottom:0';
}
if (false === strpos($rules('.app-main .btn-actionbox:not(.modal .btn-actionbox)'), 'position:sticky')) {
    $fails[] = '.btn-actionbox is no longer position:sticky';
}
if (false === strpos($rules('.app-main .btn-actionbox:not(.modal .btn-actionbox)'), 'display:flow-root')) {
    $fails[] = '.btn-actionbox does not contain its floats: it is 0px tall, '
        . 'so a pinned actionbox leaves its buttons below the window';
}

$open = $rules('.modal[aria-modal=true]');
if (!preg_match('#position:static#', $open)) {
    $fails[] = 'a row with an open modal stays sticky: the modal is painted '
        . 'inside the row\'s stacking context, under the backdrop';
}
if (!preg_match('#z-index:auto#', $open)) {
    $fails[] = 'a row with an open modal keeps its z-index: a flex item with '
        . 'a z-index is a stacking context even when static, so the modal is '
        . 'still under the backdrop';
}

// The observer: no scroll listener, and it only marks a row CSS made sticky.
if (!preg_match('#new IntersectionObserver\(.*?fog-stuck#s', $js)) {
    $fails[] = 'fog.common.js no longer marks a pinned row with .fog-stuck '
        . 'from an IntersectionObserver';
}
if (!preg_match('#\'sticky\' === window\.getComputedStyle\(el\)\.position#', $js)) {
    $fails[] = 'the observer marks rows without checking they are sticky: a '
        . 'modal-only footer straddling the window edge would get the edge';
}

if ($fails) {
    foreach ($fails as $f) {
        echo "FAIL: $f\n";
    }
    exit(1);
}
echo "PASS: sticky card actions\n";
exit(0);
