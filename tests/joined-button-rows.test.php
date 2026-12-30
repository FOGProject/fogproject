<?php
/**
 * The buttons on one side of a card's action row are joined.
 *
 * "Joined button rows" in fog-default-ui.scss does it for every float-start
 * and float-end button. A margin class on one of them breaks the run apart
 * again, and a stylesheet that was not rebuilt does nothing at all.
 *
 * Usage: php tests/joined-button-rows.test.php
 * Exit status is non-zero on any failure.
 */
$web = dirname(__DIR__) . '/packages/web';
$failed = 0;
$check = function ($name, $ok, $detail = '') use (&$failed) {
    echo ($ok ? 'PASS' : 'FAIL') . ": $name" . ($ok || '' === $detail ? '' : "\n$detail") . "\n";
    $failed += $ok ? 0 : 1;
};

$spaced = [];
$files = new \AppendIterator();
// Some pages draw their cards in the browser.
foreach (["$web/src", "$web/management/js/fog"] as $dir) {
    $files->append(new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
    ));
}
foreach ($files as $file) {
    if (!in_array($file->getExtension(), ['php', 'js'], true)) {
        continue;
    }
    $source = (string)file_get_contents($file->getPathname());
    preg_match_all('/[\'"]btn btn-[^\'"]*[\'"]/', $source, $found);
    foreach ($found[0] as $class) {
        // The commit button of the Group Membership modal: a modal footer is
        // a flex box with its own spacing, and the rule leaves it out.
        if ("'btn btn-primary float-end ms-2'" === $class
            && 'FOGPage.php' === $file->getFilename()
        ) {
            continue;
        }
        if (preg_match('/\bfloat-(start|end)\b/', $class)
            && preg_match('/\bm[sex]-\d/', $class)
        ) {
            $spaced[] = '  ' . $file->getFilename() . ": $class";
        }
    }
}
$check(
    'no floated button carries a margin class',
    !$spaced,
    implode("\n", $spaced)
);

// The Remote FOG Servers cards are drawn in the browser, and their click
// handlers find the buttons by class. remote-server-buttons-js.test.sh draws them.
$remote = (string)file_get_contents(
    "$web/management/js/fog/remoteserver/fog.remoteserver.list.js"
);
foreach ([
    ['start', 'secondary', ['edit', 'replace-token', 'test-run']],
    ['end', 'primary', ['show-images', 'show-groups', 'show-snapins', 'show-printers']],
    ['end', 'secondary', ['pull-firmware', 'host-snapins', 'host-printers']]
] as [$side, $color, $names]) {
    $handlers = [];
    if (preg_match("/actionGroup\('$side', '$color', \[(.*?)\]\)/s", $remote, $group)) {
        preg_match_all("/handler: 'remoteserver-([a-z-]+)'/", $group[1], $found);
        $handlers = $found[1];
    }
    $check(
        "Remote FOG Servers: the $color group at the $side holds " . implode(', ', $names),
        $names === $handlers
    );
}
$check(
    'Remote FOG Servers: a group and a button alone both float, so the rule joins them',
    false !== strpos($remote, "'<div class=\"btn-group float-' + side")
        && false !== strpos($remote, "buttonOpen + ' float-' + side")
);

$css = (string)file_get_contents("$web/management/css/fog-default-ui.min.css");
$check(
    'the built stylesheet joins the run and skips a hidden button and an empty group',
    false !== strpos($css, '--fog-run-left')
        && 1 === preg_match(
            '/:nth-child\(1 of :is\(\.btn,\s*\.btn-group:has\(>\s*\.btn:not\(\.d-none[^{]*\.float-end:not\(\.d-none/',
            $css
        )
);
$check(
    'the built stylesheet outlines two grays in one run',
    1 === preg_match('/:has\(>\s*\.btn-secondary[^{]*~\s*\.btn-secondary[^{]*\{[^}]*--bs-btn-bg:\s*transparent/', $css)
);
$check(
    'the built stylesheet outlines the grays of two split buttons in one run, the first and the second',
    1 === preg_match(
        '/\.btn-group\.float-start:not\([^)]*\):has\(~[^{]*~\s*\.btn-group\.float-start[^{]*>\s*\.btn-secondary,'
        . '[^{]*\)\s*~\s*\.btn-group\.float-start[^{]*\{[^}]*--bs-btn-bg:\s*transparent/',
        $css
    )
);

exit($failed > 0 ? 1 : 0);
