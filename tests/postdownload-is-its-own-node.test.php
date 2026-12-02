<?php
/**
 * The post-download script editor is a node of its own (#2322).
 *
 * A new node is several edits in several files, and a page that looks added
 * and does not work is the failure. Each assertion below is one of those
 * edits:
 *
 *   - the page class exists, answers for the node, and is declared under
 *     FOG\Pages, or FOGPageManager finds nothing and the node 404s;
 *   - the sidebar menu has an entry, or nobody can navigate to it;
 *   - the JS sits at the path Page.php loads, or the page renders and the
 *     editor is inert with nothing logged;
 *   - Page.php loads the shell mode for this node only, and the mode file
 *     is vendored where it points.
 *
 * Static: this reads the source, so it needs no database and no web server.
 *
 * Usage: php tests/postdownload-is-its-own-node.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$repo = dirname(__DIR__);
$web = $repo . '/packages/web/';

// [passed, what it means], classified in one pass at the end.
$results = [];

$page = $web . 'src/Pages/PostDownloadManagement.php';
$src = is_file($page) ? (string)file_get_contents($page) : '';

$results[] = [
    '' !== $src,
    'the page file exists at src/Pages/PostDownloadManagement.php',
];
$results[] = [
    (bool)preg_match('#class\s+PostDownloadManagement\s+extends\s+FOGPage#', $src),
    'it declares PostDownloadManagement, the class its filename promises',
];
$results[] = [
    (bool)preg_match('#public\s+\$node\s*=\s*\'postdownload\'#', $src),
    'and answers for node "postdownload"',
];
$results[] = [
    (bool)preg_match('#^namespace\s+FOG\\\\Pages;#m', $src),
    'and is declared under FOG\\Pages, the namespace loadPageClasses() '
        . 'resolves it by',
];
$results[] = [
    (bool)preg_match('#public\s+function\s+index\(\.\.\.\$args\)#', $src),
    'and its entry point is index(...$args), matching FOGPage',
];
// Each POST endpoint needs its bare GET method, or the dispatcher never
// reaches the Post handler (FOGPagePost::methodNotAllowed()).
foreach (['checkscript', 'save', 'newscript', 'removescript'] as $sub) {
    $results[] = [
        (bool)preg_match('#public\s+function\s+' . $sub . '\(\)#', $src)
            && (bool)preg_match('#public\s+function\s+' . $sub . 'Post\(\)#', $src),
        "the $sub endpoint has its bare method and its Post handler",
    ];
}

$fogpage = (string)file_get_contents($web . 'src/Base/FOGPage.php');
$results[] = [
    (bool)preg_match("#'postdownload'\s*=>\s*\[\s*_\('Post-download Scripts'\)#", $fogpage),
    'the sidebar menu has an entry for the node',
];

// Page.php builds the editor script path by hand, and the file must be there.
$pagePhp = (string)file_get_contents($web . 'src/Base/Page.php');
$results[] = [
    is_file($web . 'management/js/fog/postdownload/fog.postdownload.js'),
    'the editor script is at js/fog/postdownload/fog.postdownload.js',
];
$results[] = [
    is_file($web . 'management/js/codemirror-mode-shell.min.js'),
    'and the shell mode file is vendored at js/codemirror-mode-shell.min.js',
];
// The node block, up to the next node block: the shell mode must be inside
// the postdownload condition and outside the ipxe one.
$hasBlock = (bool)preg_match(
    "#if\s*\('postdownload'\s*===\s*\\\$node\)\s*\{[^}]*"
    . "js/codemirror-mode-shell\.min\.js[^}]*"
    . "js/fog/postdownload/fog\.postdownload\.js[^}]*\}#",
    $pagePhp
);
$results[] = [
    $hasBlock,
    'Page.php loads the shell mode and the editor script inside the '
        . 'postdownload node block',
];
$ipxeBlock = (bool)preg_match(
    "#if\s*\('ipxe'\s*===\s*\\\$node\)\s*\{[^}]*codemirror-mode-shell#",
    $pagePhp
);
$results[] = [
    !$ipxeBlock,
    'and does not load the shell mode for the ipxe node',
];
$results[] = [
    1 === preg_match_all("#codemirror-mode-shell\.min\.js#", $pagePhp)
        - 1 /* the once list */,
    'the shell mode name appears in the node block and the once list only',
];
$results[] = [
    (bool)preg_match("#'postdownload'\s*===\s*\\\$node#", $pagePhp)
        && (bool)preg_match(
            "#'ipxe'\s*===\s*\\\$node\s*\|\|\s*'postdownload'\s*===\s*\\\$node#",
            $pagePhp
        ),
    'the editor stylesheets load for the node',
];

$failed = 0;
foreach ($results as [$passed, $why]) {
    echo $passed ? "  ok    $why\n" : "  FAIL  $why\n";
    $failed += $passed ? 0 : 1;
}
echo "\n";
if ($failed > 0) {
    echo 'FAIL (' . $failed . ' of ' . count($results) . " assertions)\n";
    exit(1);
}
echo 'PASS (' . count($results) . " assertions)\n";
