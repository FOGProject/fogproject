<?php
/**
 * A list page is built by $.registerListPage, not rebuilt by hand.
 *
 * Grid consistency (#3203, rule R1b). Every management list used to copy the
 * same ~60 lines: the delete button toggle, the create modal wiring, the
 * one-request-per-click guard on #send, and a Delete selected click handler.
 * Fourteen copies drift. The one-click guard (#2723) had to be added to each
 * copy, and a page that missed it double-created.
 *
 * $.registerListPage owns that skeleton. This test fails on:
 *   - a list JS that wires the create modal itself (it names #send through a
 *     createnewSendBtn variable) instead of calling registerListPage;
 *   - a list JS in the migrated set that no longer calls registerListPage;
 *   - the webhook delivery log going back to a bare .DataTable() call, which
 *     skips the shared toolbar, the layout store and the escaping defaults;
 *   - registerListPage losing one of the options the migrated pages use, or
 *     a new option that is not documented at its definition.
 *
 * DB-free: reads the JS files.
 *
 * Usage: php tests/list-page-skeleton.test.php
 * Exit status 0 = pass, 1 = fail.
 */

$jsRoot = dirname(__DIR__) . '/packages/web/management/js/fog';
$common = $jsRoot . '/fog.common.js';
$failures = [];
$checks = 0;

/**
 * Record one check.
 *
 * @param bool   $ok   did it hold
 * @param string $what the failure text
 *
 * @return void
 */
function check($ok, $what)
{
    global $failures, $checks;
    $checks++;
    if (!$ok) {
        $failures[] = $what;
    }
}

/**
 * Read a file under the JS root, failing the run when it is missing.
 *
 * @param string $path absolute path
 *
 * @return string
 */
function js($path)
{
    if (!is_readable($path)) {
        fwrite(STDERR, "FAIL: cannot read $path\n");
        exit(1);
    }
    return file_get_contents($path);
}

// Files that keep their own create wiring, with the reason. The host list
// carries quick-task buttons in its toolbar (D13) and is decided on its own.
$ownSkeleton = [
    'host/fog.host.list.js' => 'quick tasks in the toolbar, decided by D13',
];

$iterator = new \RecursiveIteratorIterator(
    new \RecursiveDirectoryIterator($jsRoot, \FilesystemIterator::SKIP_DOTS)
);
foreach ($iterator as $file) {
    if ('js' !== $file->getExtension()) {
        continue;
    }
    $rel = substr($file->getPathname(), strlen($jsRoot) + 1);
    if (isset($ownSkeleton[$rel])) {
        continue;
    }
    $src = js($file->getPathname());
    check(
        false === strpos($src, 'createnewSendBtn'),
        "$rel wires the create modal by hand (createnewSendBtn); call "
        . '$.registerListPage instead'
    );
}

// The pages moved onto registerListPage in this change.
$migrated = [
    'snapin/fog.snapin.list.js',
    'printer/fog.printer.list.js',
    'bundle/fog.bundle.list.js',
    'storagenode/fog.storagenode.list.js',
    'software/fog.software.list.js',
    'ipxe/fog.ipxe.list.js',
    'image/fog.image.list.js',
    'bootpins/fog.bootpins.list.js',
    'ipxe/fog.ipxe.recentlydeleted.js',
    'fossecret/fog.fossecret.list.js',
    'apitokens/fog.apitokens.list.js',
    'webhooks/fog.webhooks.list.js',
    'host/fog.host.pending.js',
    'host/fog.host.pendingMacs.js',
    'winpe/fog.winpe.list.js',
    'syncpath/fog.syncpath.list.js',
];
foreach ($migrated as $rel) {
    $src = js("$jsRoot/$rel");
    check(
        false !== strpos($src, '$.registerListPage('),
        "$rel does not call \$.registerListPage"
    );
    check(
        false === strpos($src, "$('#dataTable').registerTable("),
        "$rel builds its main grid with registerTable again"
    );
    check(
        false === strpos($src, '.on(\'click\', function() {'
            . "\n        disableButtons(true);\n        \$.deleteSelected")
        && 1 !== preg_match(
            '/deleteSelected\.on\(\'click\'/',
            $src
        ),
        "$rel binds its own Delete selected click handler"
    );
}

// The webhook delivery log is a registerTable grid, like every other.
$hooks = js("$jsRoot/webhooks/fog.webhooks.list.js");
check(
    1 === preg_match(
        '/\$\(\'#webhookDeliveriesTable\'\)\s*\.registerTable\(/',
        $hooks
    ),
    'the webhook delivery log is not built with registerTable'
);
check(
    1 !== preg_match(
        '/\$\(\'#webhookDeliveriesTable\'\)\s*\.DataTable\(/',
        $hooks
    ),
    'the webhook delivery log is built with a bare .DataTable() again'
);

// The options the migrated pages rely on, each with its default kept so a
// caller that passes none behaves as before, and each documented where it is
// defined.
$src = js($common);
$start = strpos($src, '$.registerListPage = function');
check(false !== $start, 'registerListPage not found in fog.common.js');
$doc = substr($src, max(0, $start - 4500), 4500);
$body = substr($src, $start, 4200);
$options = [
    'type' => "opts.type || 'post'",
    'serverSide' => 'opts.serverSide !== false',
    'createModal' => 'opts.createModal !== false',
    'deleteButton' => "opts.deleteButton || '#deleteSelected'",
    'deleteOpts' => 'opts.deleteOpts',
    'reloadAfterCreate' => 'opts.reloadAfterCreate',
    'reloadAfterDelete' => 'opts.reloadAfterDelete',
    'onCreate' => "typeof opts.onCreate === 'function'",
    'onSelect' => "typeof opts.onSelect === 'function'",
    'processTarget' => 'opts.processTarget',
    'tableOpts' => 'opts.tableOpts',
];
foreach ($options as $name => $needle) {
    check(
        false !== strpos($body, $needle),
        "registerListPage no longer reads option $name"
    );
    check(
        1 === preg_match('/^ \*\s+' . $name . '\s/m', $doc),
        "registerListPage option $name is not documented at its definition"
    );
}
// The deep link is applied to server-side grids only, as it always was.
check(
    false !== strpos($body, 'serverSide && Common.search'),
    'registerListPage applies the ?search= link to a client-side grid'
);

// FOGPage::process() adds a generic Delete selected on a list sub. A page that
// passes its own #deleteSelected in $buttons (API tokens, Boot PINs, Webhooks)
// must not get a second one beside it.
$page = js(dirname(__DIR__) . '/packages/web/src/Base/FOGPage.php');
check(
    1 === preg_match(
        '/strpos\(\$buttons, \'id="deleteSelected"\'\)\s*\)\s*\{\s*\$actionbox \.= self::makeButton\(\s*\'deleteSelected\'/',
        $page
    ),
    'FOGPage::process() draws its own Delete selected even when the page '
    . 'passed one in $buttons'
);

// check() writes the globals; read them back so the analyzer sees the writes.
$failed = $GLOBALS['failures'];
$total = $GLOBALS['checks'];
if (count($failed)) {
    fwrite(STDERR, 'FAIL (' . count($failed) . " of $total):\n");
    foreach ($failed as $f) {
        fwrite(STDERR, "  - $f\n");
    }
    exit(1);
}
echo "OK: $total checks\n";
exit(0);
