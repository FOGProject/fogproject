<?php
/**
 * The Log Viewer lists the logs of FOGBase::logFault(), and a line there does
 * not hold the value that a database error quotes (#4377).
 *
 * Usage: php tests/fault-log-in-log-viewer.test.php
 * Exit status 0 = pass, 1 = fail.
 */

use FOG\Base\FOGBase;
use FOG\Pages\LogViewerManagement;

require_once __DIR__ . '/lib/fog-test-harness.php';
FogTestHarness::boot('fault-log-in-log-viewer');

$t = new FogChecks();

$pick = new \ReflectionMethod(LogViewerManagement::class, '_faultLogs');
$pick->setAccessible(true);
$dir = '/var/log/fog/';
$t->check(
    'each fault log has a label of its own, and no other log is taken',
    [
        'FOG Errors (services)' => $dir . 'faults/faults-service.log',
        'FOG Errors (web pages)' => $dir . 'faults/faults-web.log',
        'FOG Errors (services of root)' => $dir . 'root-faults/faults-service.log'
    ] === $pick->invoke(null, [
        $dir . 'fogscheduler.log',
        $dir . 'faults/faults-service.log',
        $dir . 'faults/faults-web.log',
        $dir . 'faults/faults-web.log.1',
        $dir . 'faults-web.log',
        $dir . 'root-faults/faults-service.log'
    ])
);
$t->check('a node with no fault log adds nothing', [] === $pick->invoke(null, null));
$source = (string)file_get_contents(
    dirname(__DIR__) . '/packages/web/src/Pages/LogViewerManagement.php'
);
$t->check(
    'index() adds them to the list of the node',
    false !== strpos($source, '+= self::_faultLogs($fogfiles)')
);

// The texts of MariaDB and MySQL. TEST-ONLY marks the value.
$cases = [
    "Duplicate entry 'TEST-ONLY' for key 'uName'" => "Duplicate entry '...' for key 'uName'",
    "Duplicate entry 'TEST-ONLY for key 'a'' for key 't.b'" => "Duplicate entry '...' for key 't.b'",
    "1366 Incorrect integer value: 'TEST-ONLY' for column `fog`.`hosts`.`hostID` at row 1"
        => "1366 Incorrect integer value: '...' for column `fog`.`hosts`.`hostID` at row 1",
    "Truncated incorrect DOUBLE value: 'TEST-ONLY'" => "Truncated incorrect DOUBLE value: '...'",
    "1525 Incorrect DATETIME value: 'TEST-ONLY'" => "1525 Incorrect DATETIME value: '...'",
    "Invalid utf8mb4 character string: 'TEST-ONLY'" => "Invalid utf8mb4 character string: '...'",
    "Cannot convert string 'TEST-ONLY' from binary to utf8mb4" => "Cannot convert string '...' from binary to utf8mb4",
    "error in your SQL syntax near 'x='TEST-ONLY'' at line 1" => "error in your SQL syntax near '...' at line 1",
    "Truncated incorrect DOUBLE value: 'TEST-ONLY' | UPDATE hosts SET a = '?' LIMIT 1"
        => "Truncated incorrect DOUBLE value: '...' | UPDATE hosts SET a = '?' LIMIT 1",
    "Truncated incorrect DOUBLE value: 'O'TEST-ONLY'" => "Truncated incorrect DOUBLE value: '...'",
    "Error Code: 1, Debug: SQL: [20] SELECT 'TEST-ONLY'" => 'Error Code: 1, Debug',
    "Duplicate entry 'TEST-ONLY' for key 'a'\nDuplicate entry 'TEST-ONLY' for key 'b'"
        => "Duplicate entry '...' for key 'a'\nDuplicate entry '...' for key 'b'",
    "Unknown column 'hostArch' in 'INSERT INTO'" => "Unknown column 'hostArch' in 'INSERT INTO'"
];
foreach ($cases as $in => $want) {
    $t->check('masked: ' . $want, $want === FOGBase::maskQueryValues($in));
}
// PDODB names the server's text two times in one message.
$twice = FOGBase::maskQueryValues(
    "Error: Duplicate entry 'TEST-ONLY' for key 'a' Error Message: Duplicate entry 'TEST-ONLY' for key 'a'"
);
$t->check('a text that comes twice shows no value', false === strpos($twice, 'TEST-ONLY'));
$t->check('and still names the key', false !== strpos($twice, "for key 'a'"));

$reader = (string)file_get_contents(dirname(__DIR__) . '/packages/web/status/logtoview.php');
$t->check(
    'logtoview.php hides the values in both folders, before it sends the lines',
    1 === preg_match(
        '~#/\(root-\)\?faults/\$#.{0,40}\$folder\)\) \{\s*\$output = FOGCore::maskQueryValues\(\$output\);~s',
        $reader
    )
);

// The real writer, not only the helper.
$log = tempnam(sys_get_temp_dir(), 'fault');
ini_set('error_log', $log);
FOGBase::logFault("Database save failed: Duplicate entry 'TEST-ONLY' for key 'uName'");
$line = (string)file_get_contents($log);
unlink($log);
$t->check(
    'logFault() writes the line without the value',
    false !== strpos($line, "Duplicate entry '...' for key 'uName'")
        && false === strpos($line, 'TEST-ONLY')
);

$t->finish();
