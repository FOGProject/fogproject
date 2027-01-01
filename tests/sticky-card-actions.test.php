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
    || !preg_match('#bottom:var\(--fog-keyboard, ?0(?:px)?\)#', $sticky)
) {
    $fails[] = 'the card footer is no longer sticky at the bottom, raised by '
        . 'the height of a phone keyboard (#3940)';
}
if (false === strpos($rules('.app-main .btn-actionbox:not(.modal .btn-actionbox)'), 'position:sticky')) {
    $fails[] = '.btn-actionbox is no longer position:sticky';
}
if (!preg_match(
    '#bottom:var\(--fog-keyboard, ?0(?:px)?\)#',
    $rules('.app-main .btn-actionbox:not(.modal .btn-actionbox)')
)) {
    $fails[] = 'a phone keyboard covers the pinned .btn-actionbox (#3940)';
}
if (!preg_match('#visualViewport.{0,1200}--fog-keyboard#s', $js)) {
    $fails[] = 'nothing in fog.common.js sets --fog-keyboard: a phone keyboard '
        . 'covers every pinned row (#3940)';
}
if (!preg_match('#--fog-keyboard.{0,80}\bwatch\(gap\)#s', $js)) {
    $fails[] = 'the observer keeps the old bottom edge when a row is raised: '
        . 'the row loses the line that separates it from the content (#3940)';
}
if (false === strpos($rules('.app-main .btn-actionbox:not(.modal .btn-actionbox)'), 'display:flow-root')) {
    $fails[] = '.btn-actionbox does not contain its floats: it is 0px tall, '
        . 'so a pinned actionbox leaves its buttons below the window';
}

// The Active Directory tabs (host, and group through adFieldsToDisplay) put a
// <form> and a <div> between the card and its footer. A selector that only
// takes `.card > .card-footer` leaves that footer below the fold.
$twoWrappers = '.app-main .card:not(.modal .card)>:not(.card,.modal)>'
    . ':not(.card,.modal)>.card-footer:has(>:not(.modal))';
if (false === strpos($rules($twoWrappers), 'position:sticky')) {
    $fails[] = 'a card footer behind a form and a wrapper div (the Active '
        . 'Directory tabs) is not sticky';
}
// The other half: the AD markup still has at most those two wrappers. A third
// one would put the footer out of the selector's reach with nothing failing.
$adCards = 0;
foreach (['Pages/HostManagement.php', 'Base/FOGPage.php'] as $file) {
    $src = file_get_contents($root . '/packages/web/src/' . $file);
    // The wrapper div has no ID (#3709), so its comment is the marker.
    $at = strpos($src, 'the tab pane has $node-active-directory (#3709).');
    if (false === $at) {
        continue;
    }
    $before = substr($src, max(0, $at - 900), 900);
    $after = substr($src, $at, 400);
    $body = strpos($after, 'card-body');
    $foot = strpos($after, 'card-footer');
    // card, then the form, then the wrapper div holding the card-body and,
    // after the one </div> that closes the body, the footer.
    if (false !== strpos($before, '<div class="card card-primary card-outline">')
        && false !== strpos($before, 'makeFormTag(')
        && false !== $body && false !== $foot && $body < $foot
        && 1 === substr_count(substr($after, $body, $foot - $body), '</div>')
    ) {
        $adCards++;
    }
}
if ($adCards < 2) {
    $fails[] = 'the host and group Active Directory cards no longer render as '
        . 'card > form > div > (card-body, card-footer): check the footer is '
        . 'still within two wrappers of its card, then update this check';
}

// Above all in-flow content (input-group focus is 5, DataTables' processing
// box is 10), below dropdowns (1000); the info card stays on top of the bar.
$z = function ($body) {
    return preg_match('#z-index:(\d+)#', $body, $m) ? (int)$m[1] : null;
};
$barZ = $z($rules('.app-main .card:not(.modal .card)>.card-footer:has(>:not(.modal))'));
$boxZ = $z($rules('.app-main .btn-actionbox:not(.modal .btn-actionbox)'));
$infoZ = $z($rules('#edit-info-card'));
foreach (['footer' => $barZ, 'actionbox' => $boxZ] as $what => $v) {
    if (null === $v || $v <= 10 || $v >= 100) {
        $fails[] = "the pinned $what's z-index is " . var_export($v, true)
            . ': it must be over in-flow content (up to 10) and under '
            . 'DataTables\' responsive modal (100) and dropdowns';
    }
}
if (null === $infoZ || null === $barZ || $infoZ <= $barZ) {
    $fails[] = '#edit-info-card is not above the pinned footer: on a short '
        . 'window the footer would cover the record\'s name';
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
if (!preg_match('#toggle\(\'fog-stuck\'#', $js)
    || false === strpos($js, 'new IntersectionObserver(mark,')
) {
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
