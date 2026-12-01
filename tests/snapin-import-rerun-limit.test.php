<?php
/**
 * A snapin import row is held to the Max reboot re-runs range (1 to 20).
 *
 * FOGPage::importText() sets every field with set(), which stores any value.
 * For a snapin it now runs rerunLimit through Snapin::parseRerunLimit(), so a
 * bad value fails its own row, with the same message as the form and the API,
 * and the rows around it still import. Driven through the real importText()
 * of the real snapin import page, with a JSON document so the row names its
 * own columns.
 *
 * Usage: php tests/snapin-import-rerun-limit.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('snapin-import-rerun-limit');
FogTestHarness::fakeDb();

use FOG\Router\Route;

$t = new FogChecks();

$page = Route::importExportPage('snapin', 'import');
$rows = [];
foreach (['999', '0', 'abc', '8'] as $i => $limit) {
    $rows[] = [
        'name' => 'probe' . $i,
        'file' => 'probe.exe',
        'rerunLimit' => $limit
    ];
}
list($code, $body) = $page->importText(
    json_encode(['format' => 'fog-export', 'version' => 1, 'type' => 'snapin', 'rows' => $rows]),
    true
);
$text = (string)($body['warning'] ?? $body['error'] ?? $body['msg'] ?? '');
$message = 'Max reboot re-runs must be a whole number from 1 to 20.';
foreach ([1 => '999', 2 => '0', 3 => 'abc'] as $row => $limit) {
    $t->check(
        'row ' . $row . ' with rerunLimit ' . $limit . ' is refused',
        false !== strpos($text, 'Row #' . $row . ': ' . $message)
    );
}
$t->check(
    'row 4 with rerunLimit 8 is not refused',
    false === strpos($text, 'Row #4')
);
$t->check(
    'the import reports a partial success',
    'Import Partially Succeeded' === ($body['title'] ?? '')
);

// The accepted row on its own imports clean: no failed row, no warning.
list($code, $body) = $page->importText(
    json_encode(['format' => 'fog-export', 'version' => 1, 'type' => 'snapin', 'rows' => [$rows[3]]]),
    true
);
$t->check(
    'a lone row with rerunLimit 8 imports without a failure',
    'Import Succeeded' === ($body['title'] ?? '') && isset($body['msg'])
);

$t->finish();
