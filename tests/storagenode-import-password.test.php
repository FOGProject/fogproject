<?php
/**
 * A storage node import row with no password fails with its own message
 * (scorecard row 74).
 *
 * The export leaves a node's FTP password out, and an import only adds
 * nodes. FOGPage::importText() refuses a storage node row whose password is
 * blank or absent, by StorageNode::targetChangeRefusal(): a new node has a
 * new address. The row fails, the other rows import. A row that carries a
 * password imports. Driven through the real importText() of the real storage
 * node import page, with JSON (sparse rows too) and a CSV with a header.
 *
 * Usage: php tests/storagenode-import-password.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('storagenode-import-password');
FogTestHarness::fakeDb();

use FOG\Router\Route;

$t = new FogChecks();
$message = 'No password in this row. An export leaves it out; add the node password in the pass column.';

$page = Route::importExportPage('storagenode', 'import');
$node = [
    'ip' => '192.0.2.10',
    'path' => '/images',
    'ftppath' => '/images',
    'snapinpath' => '/opt/fog/snapin',
    'user' => 'fogproject',
];
$rows = [
    // Row 1: the shape an export gives, no pass key at all.
    ['name' => 'exported'] + $node,
    // Row 2: a pass column left blank.
    ['name' => 'blankpass', 'pass' => '   '] + $node,
    // Row 3: a password: imports.
    ['name' => 'withpass', 'pass' => 'secret'] + $node,
];
list($code, $body) = $page->importText(
    json_encode(['format' => 'fog-export', 'version' => 1, 'type' => 'storagenode', 'rows' => $rows]),
    true
);
$text = (string)($body['warning'] ?? $body['error'] ?? $body['msg'] ?? '');
$t->check("the import answers 202 (got $code)", 202 === $code);
$t->check('row 1 (no pass key) fails with the password message', false !== strpos($text, 'Row #1: ' . $message));
$t->check('row 2 (a blank pass) fails with the password message', false !== strpos($text, 'Row #2: ' . $message));
$t->check('row 3 (a password) is not refused', false === strpos($text, 'Row #3'));
$t->check('the import reports a partial success', 'Import Partially Succeeded' === ($body['title'] ?? ''));
$t->check('no generic required-field message', false === strpos($text, 'Required database field is empty'));

// A CSV with a header and no pass column: every row fails the same way,
// and the missing column raises nothing.
$csv = "name,ip,path,ftppath,user\n"
    . "csvnode,192.0.2.11,/images,/images,fogproject\n";
list($code, $body) = $page->importText($csv, false);
$text = (string)($body['warning'] ?? $body['error'] ?? $body['msg'] ?? '');
$t->check('a CSV row with no pass column fails with the password message', false !== strpos($text, 'Row #2: ' . $message));

// The row with a password on its own imports clean.
list($code, $body) = $page->importText(
    json_encode(['format' => 'fog-export', 'version' => 1, 'type' => 'storagenode', 'rows' => [$rows[2]]]),
    true
);
$t->check(
    'a lone row with a password imports without a failure (' . json_encode($body) . ')',
    'Import Succeeded' === ($body['title'] ?? '') && isset($body['msg'])
);

$t->finish();
