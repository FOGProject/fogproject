<?php
/**
 * An import that imported no row says "Import Failed" (#3731).
 *
 * The title said "Import Partially Succeeded" with 0 rows imported. Driven
 * through the real FOGPage::importText() of the storage node import page,
 * where a row with no password fails and a row with one imports.
 *
 * The "already exist" case is in tests/import-result-counts-db.test.php.
 *
 * Usage: php tests/import-result-title.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require __DIR__ . '/lib/fog-test-harness.php';

FogTestHarness::boot('import-result-title');
FogTestHarness::fakeDb();

use FOG\Router\Route;

$t = new FogChecks();
$page = Route::importExportPage('storagenode', 'import');
$head = "name,ip,path,ftppath,user,pass\n";
$bad = "nopass%d,192.0.2.%d,/images,/images,fogproject,\n";
$good = "withpass%d,192.0.2.%d,/images,/images,fogproject,secret\n";

$cases = [
    'nothing imported' => [
        sprintf($bad, 1, 11) . sprintf($bad, 2, 12),
        'Imported: 0. Already exist: 0. Failed: 2.',
        'Import Failed',
    ],
    'some imported' => [
        sprintf($good, 3, 13) . sprintf($bad, 4, 14),
        'Imported: 1. Already exist: 0. Failed: 1.',
        'Import Partially Succeeded',
    ],
    'all imported' => [
        sprintf($good, 5, 15) . sprintf($good, 6, 16),
        'Imported: 2. Already exist: 0. Failed: 0.',
        'Import Succeeded',
    ],
];
foreach ($cases as $name => list($rows, $counts, $title)) {
    list($code, $body) = $page->importText($head . $rows, false);
    $text = (string)($body['warning'] ?? $body['msg'] ?? '');
    $t->check("$name: the status is 202 (got $code)", 202 === $code);
    $t->check("$name: the counts, got " . json_encode($text), false !== strpos($text, $counts));
    $t->check("$name: the title is '$title', got " . json_encode($body['title'] ?? null), $title === ($body['title'] ?? ''));
}

$t->finish();
