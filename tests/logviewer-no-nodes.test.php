<?php
/**
 * The Log Viewer page with no enabled storage node shows an empty log list and
 * gives no PHP warning (#4386).
 *
 * The list of logs is filled for each node. With no node it stayed null, and
 * the loop that prints it warned.
 *
 * Usage: php tests/logviewer-no-nodes.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Pages\LogViewerManagement;

require __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('logviewer-no-nodes');

$t = new FogChecks();
$db = FogTestHarness::fakeDb();
// No query on the node table answers a row, so a group has no enabled node.
$db->pdo->rowFactory = static function ($columns, $n) {
    return preg_grep('/^ngm/', $columns) ? null : FogFakePdo::defaultRow($columns, $n);
};

foreach (['no storage group' => 0, 'a storage group with no enabled node' => 1] as $case => $groups) {
    $db->pdo->rowCount = $groups;
    $db->pdo->countValue = $groups;
    $warnings = [];
    // Not a deprecation: those depend on the PHP version.
    set_error_handler(static function ($level, $text, $file, $line) use (&$warnings) {
        $warnings[] = $text . ' at ' . basename($file) . ':' . $line;
        return true;
    }, E_ALL & ~E_DEPRECATED);
    ob_start();
    (new LogViewerManagement())->index();
    $html = (string)ob_get_clean();
    restore_error_handler();

    $t->check($case . ': no PHP warning (got ' . json_encode($warnings) . ')', [] === $warnings);
    $t->check(
        $case . ': the log list is there and empty',
        1 === preg_match('#<select[^>]*id="logToView"[^>]*></select>#', $html)
    );
    $t->check($case . ': the rest of the page is there', false !== strpos($html, 'id="linesToView"'));
}

$t->finish();
