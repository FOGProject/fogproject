<?php
/**
 * The name of the signed-in user is readable in the side menu when it is not
 * a link.
 *
 * The side menu is dark in both themes. A span takes the text color of the
 * page, which is dark in the light theme. The style gives it the text color
 * of the menu itself.
 *
 * This reads the source and the two compiled style files.
 *
 * Usage: php tests/sidebar-user-name-contrast.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$web = dirname(__DIR__) . '/packages/web/management/';
$shell = (string)file_get_contents($web . 'other/index.php');
$lte = (string)file_get_contents($web . 'css/adminlte4.min.css');
$scss = (string)file_get_contents($web . 'css/fog-default-ui.scss');
$min = (string)file_get_contents($web . 'css/fog-default-ui.min.css');
$fail = 0;
$check = function ($ok, $what) use (&$fail) {
    echo ($ok ? 'ok   ' : 'FAIL ') . $what . "\n";
    if (!$ok) {
        $fail = 1;
    }
};
// The relative luminance of a #rrggbb color (WCAG 2).
$luminance = function ($hex) {
    $sum = 0;
    foreach ([0.2126, 0.7152, 0.0722] as $i => $weight) {
        $c = hexdec(substr($hex, 1 + 2 * $i, 2)) / 255;
        $sum += $weight * ($c <= 0.03928 ? $c / 12.92 : pow(($c + 0.055) / 1.055, 2.4));
    }
    return $sum;
};

$check(
    1 === preg_match('/<aside class="app-sidebar bg-body-secondary[^"]*" data-bs-theme="dark">/', $shell),
    'the side menu has the dark theme and the secondary background in both themes'
);
$check(
    false !== strpos($shell, '<span class="fog-user d-block">'),
    'the name that is not a link is a span'
);
$check(
    1 === preg_match('/\.app-sidebar span\.fog-user\{color:var\(--bs-body-color\)\}/', $min),
    'the compiled css gives it the text color of the side menu'
);
$check(
    1 === substr_count($scss, '.app-sidebar span.fog-user {'),
    'the scss has the rule too, so the next build keeps it'
);

$dark = preg_match('/\[data-bs-theme=dark\]\{(color-scheme:dark;[^}]*)\}/', $lte, $m) ? $m[1] : '';
$text = preg_match('/--bs-body-color:(#[0-9a-f]{6});/i', $dark, $m) ? $m[1] : '#000000';
$back = preg_match('/--bs-secondary-bg:(#[0-9a-f]{6});/i', $dark, $m) ? $m[1] : '#000000';
$ratio = ($luminance($text) + 0.05) / ($luminance($back) + 0.05);
$check(
    $ratio >= 4.5,
    sprintf('the contrast of %s on %s is 4.5 or more, got %.2f', $text, $back, $ratio)
);
exit($fail);
