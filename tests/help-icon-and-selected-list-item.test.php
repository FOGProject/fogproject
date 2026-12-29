<?php
/**
 * Two rules of the shared page code that no single page can break or fix.
 *
 *  - A click on a help icon does not click the field. makeInfoTooltip() puts
 *    the icon inside the <label>, so its click also reached the checkbox.
 *  - In dark mode, the selected entry of a list keeps its blue fill. The dark
 *    rules outrank Bootstrap's .list-group-item.active, so each rule that
 *    paints a list entry must leave the selected one out.
 *
 * Usage: php tests/help-icon-and-selected-list-item.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$web = dirname(__DIR__) . '/packages/web';
$fails = [];

$page = file_get_contents($web . '/src/Base/FOGPage.php');
$js = file_get_contents($web . '/management/js/fog/fog.common.js');
if (false === strpos($page, ' data-bs-trigger="click"')) {
    $fails[] = 'makeInfoTooltip() no longer writes data-bs-trigger="click"; the click handler finds its icons by it';
}
if (!preg_match(
    '/\.on\(\'click\.fogReveal\', \'label \[data-bs-trigger="click"\]\', function\(e\) \{[^}]*e\.preventDefault\(\);/',
    $js
)) {
    $fails[] = 'fog.common.js does not stop the click of a help icon inside a label';
}

$css = file_get_contents($web . '/management/css/fog-default-ui.min.css');
preg_match_all('/([^{}]+)\{([^{}]*)\}/', $css, $rules, PREG_SET_ORDER);
$seen = 0;
foreach ($rules as $rule) {
    if (false === strpos($rule[2], 'background-color')) {
        continue;
    }
    foreach (explode(',', $rule[1]) as $selector) {
        if (!preg_match('/data-bs-theme=dark.*\.list-group-item(?![\w-])/', $selector)) {
            continue;
        }
        $seen++;
        if (false === strpos($selector, '.list-group-item:not(.active)')) {
            $fails[] = "the dark rule \"$selector\" also paints the selected entry";
        }
    }
}
if (0 === $seen) {
    $fails[] = 'no dark rule for .list-group-item was found in fog-default-ui.min.css';
}

foreach ($fails as $fail) {
    echo "FAIL: $fail\n";
}
echo $fails ? '' : "PASS: help icon and selected list item\n";
exit($fails ? 1 : 0);
