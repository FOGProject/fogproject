<?php
/**
 * The replicator's transfer log names, and the Log Viewer that lists them.
 *
 * FOGService::_transferLogName() names each item's transfer log
 * <log>.<item>.transfer.<node>.log. FOGSyncReplicator runs sync paths,
 * snapins and images in one process (#2336), so its names also carry the
 * kind; image names are as before, because the image pass names them after
 * fogreplicator.log.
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

// #3924: root writes these logs, and a node name is free text.
$check(
    'a slash in a node name does not take the log out of its folder',
    '/opt/fog.d/log/fogreplicator.Win10.transfer.x.log'
        === $name('/opt/fog.d/log/fogreplicator.log', 'Image', 'Win10', 'a/../../x')
);
$check(
    'a short log name keeps its folder, and the viewer finds the transfer log',
    '/opt/fog.d/log/r.syncpath.Drivers.transfer.node2.log'
        === $name('/opt/fog.d/log/r', 'SyncPath', 'Drivers', 'node2')
    && ['syncpath.Drivers (node2)' => '/l/r.syncpath.Drivers.transfer.node2.log']
        === TransferLogNames::_transferLogs(['/l/r.syncpath.Drivers.transfer.node2.log'], 'r')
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

// The image pass of the sync service (#2336) keeps the image log name, and the
// viewer reads it with the constant, not the deleted IMAGEREPLICATORLOGFILENAME
// setting. An image transfer log is still labeled "Image Transfer Log".
$viewer = (string)file_get_contents($web . 'Pages/LogViewerManagement.php');
$check(
    'the viewer lists image transfer logs by SyncReplicator::IMAGE_TRANSFER_LOG',
    1 === preg_match(
        '/_transferLogs\(\s*\$fogfiles,\s*SyncReplicator::IMAGE_TRANSFER_LOG\s*\)/',
        $viewer
    )
);
$check(
    'the viewer no longer reads the deleted image log setting',
    false === strpos($viewer, 'IMAGEREPLICATORLOGFILENAME')
);
$check(
    'an image transfer log is labeled Image Transfer Log',
    false !== strpos($viewer, "_('%s Image Transfer Log')")
);
$sync = (string)file_get_contents($web . 'Service/SyncReplicator.php');
$check(
    'the image pass names its transfer logs after the shared constant',
    false !== strpos($sync, "'transferLog' => self::IMAGE_TRANSFER_LOG")
);
// Round trip: a log written under the name the descriptor uses is found by the
// viewer under the name the viewer passes. Both read the one constant.
$haveConst = 1 === preg_match(
    "/const IMAGE_TRANSFER_LOG = '([^']+)';/",
    $sync,
    $cm
);
$check('the constant is declared once with a log name', $haveConst);
$constName = $haveConst ? $cm[1] : '';
$written = $dir . $name($constName, 'Image', 'Win11', 'node9');
$check(
    'the viewer finds an image transfer log written under the descriptor name',
    ['Win11 (node9)' => $written]
        === TransferLogNames::_transferLogs([$written], $constName)
);

echo $fails ? "$fails failed\n" : "all passed\n";
exit($fails ? 1 : 0);
