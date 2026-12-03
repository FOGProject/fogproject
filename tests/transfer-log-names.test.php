<?php
/**
 * The replicator's transfer log names, and the Log Viewer that lists them.
 *
 * FOGService::_transferLogName() names each item's transfer log
 * <log>.<item>.transfer.<node>.log. FOGSyncReplicator runs sync paths and
 * snapins in one process (#2336), so its names also carry the kind; image
 * names are as before.
 *
 * LogViewerManagement::_transferLogs() picks those files out of a node's log
 * list. Its old pattern was "<log>.transfer" with the ".log" still on, so it
 * matched no transfer log at all, and the viewer never listed one.
 *
 * Both methods are the REAL ones, lifted from the source. They need nothing
 * from the class around them.
 *
 * Usage: php tests/transfer-log-names.test.php
 * Exit status 0 = pass, 1 = fail.
 */

require_once __DIR__ . '/lib/fog-test-harness.php';

$web = dirname(__DIR__) . '/packages/web/src/';
eval(
    "class TransferLogNames {\n"
    . FogTestHarness::liftMethod($web . 'Service/FOGService.php', '_transferLogName')
    . FogTestHarness::liftMethod($web . 'Pages/LogViewerManagement.php', '_transferLogs')
    . "}\n"
);

$fails = 0;
$check = function ($what, $ok) use (&$fails) {
    echo ($ok ? 'PASS' : 'FAIL'), ": $what\n";
    $fails += $ok ? 0 : 1;
};

$name = function ($log, $type, $item, $node) {
    return TransferLogNames::_transferLogName($log, $type, $item, $node);
};

$check(
    'an image log keeps the name it had before #2336',
    'fogreplicator.Win10.transfer.node2.log'
        === $name('fogreplicator.log', 'Image', 'Win10', 'node2')
);
$check(
    'a sync path and a snapin of the same name get different logs',
    'fogsyncreplicator.syncpath.Drivers.transfer.node2.log'
        === $name('fogsyncreplicator.log', 'SyncPath', 'Drivers', 'node2')
    && 'fogsyncreplicator.snapin.Drivers.transfer.node2.log'
        === $name('fogsyncreplicator.log', 'Snapin', 'Drivers', 'node2')
);

$dir = '/opt/fog/log/';
$files = [
    $dir . 'fogreplicator.log',
    $dir . 'fogreplicator.Win10.transfer.node2.log',
    $dir . 'fogreplicator.Win10.transfer.node3.log',
    $dir . 'fogsyncreplicator.log',
    $dir . 'fogsyncreplicator.syncpath.Drivers.transfer.node2.log',
    $dir . 'fogsyncreplicator.snapin.Drivers.transfer.node2.log',
    $dir . 'fogscheduler.log',
    // Ends with the image log's name, but is not the image replicator's.
    $dir . 'xfogreplicator.A.transfer.node2.log',
];

$img = TransferLogNames::_transferLogs($files, 'fogreplicator.log');
$check(
    'the viewer lists each image transfer log, one per item and node',
    [
        'Win10 (node2)' => $dir . 'fogreplicator.Win10.transfer.node2.log',
        'Win10 (node3)' => $dir . 'fogreplicator.Win10.transfer.node3.log',
    ] === $img
);
$sync = TransferLogNames::_transferLogs($files, 'fogsyncreplicator.log');
$check(
    'the viewer lists the sync path and the snapin log of the same name',
    [
        'syncpath.Drivers (node2)' => $dir . 'fogsyncreplicator.syncpath.Drivers.transfer.node2.log',
        'snapin.Drivers (node2)' => $dir . 'fogsyncreplicator.snapin.Drivers.transfer.node2.log',
    ] === $sync
);
$check(
    'an empty log name setting lists nothing',
    [] === TransferLogNames::_transferLogs($files, '')
);

echo $fails ? "$fails failed\n" : "all passed\n";
exit($fails ? 1 : 0);
