<?php
/**
 * No node-side code path writes nfsGroupMembers except the sync stamps
 * (#2987, ADR 0060).
 *
 * A storage node runs the service classes under packages/web/src/Service/
 * and the daemons under packages/service/. After #2987 its database user may
 * update `nfsGroupMembers` only for ngmSyncCycleStart and ngmSyncCycleEnd
 * (FOGReplicator::_stampCycle). Every other change of a node record goes
 * through the main server. The check reads the source and refuses:
 *  - an INSERT, UPDATE, DELETE or REPLACE statement on nfsGroupMembers in
 *    those trees, except the stamp UPDATE of FOGReplicator and the pin UPDATE
 *    of MasterPin that runs only after the storage-node return;
 *  - a StorageNode object that is saved in those trees.
 * The test reads the source, so it proves the shape and not the path: a
 * dynamic table name would pass it. The behavior is pinned by
 * node-register-client.test.php and node-report-pin.test.php.
 *
 * Usage: php tests/node-side-nfsgroupmembers-writes.test.php
 * Exit status 0 = pass, 1 = fail.
 *
 * PHP version 7.4+
 *
 * @category Tests
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

$root = dirname(__DIR__) . '/packages';
$files = [];
foreach ([$root . '/web/src/Service', $root . '/service'] as $tree) {
    if (!is_dir($tree)) {
        continue;
    }
    $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($tree, \FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ('php' === $f->getExtension()) {
            $files[] = $f->getPathname();
        }
    }
}
sort($files);
$fail = [];
$write = '/\b(?:INSERT\s+(?:IGNORE\s+)?INTO|UPDATE|DELETE\s+FROM|REPLACE\s+INTO)\s+`?nfsGroupMembers`?/i';
$found = [];
foreach ($files as $file) {
    $src = (string)file_get_contents($file);
    $short = substr($file, strlen($root) + 1);
    if (preg_match_all($write, $src, $m, PREG_OFFSET_CAPTURE)) {
        foreach ($m[0] as $hit) {
            $found[] = [$short, $src, (int)$hit[1]];
        }
    }
    // A StorageNode built and saved in one statement.
    foreach (explode(';', $src) as $stmt) {
        if (false !== strpos($stmt, 'StorageNode') && 1 === preg_match('/->\s*save\s*\(/', $stmt)
            && 1 === preg_match('/new\s+StorageNode\b|StorageNode\s*\(/', $stmt)
        ) {
            $fail[] = "$short saves a StorageNode";
        }
    }
}
foreach ($found as [$short, $src, $at]) {
    $window = substr($src, $at, 200);
    if ('web/src/Service/FOGReplicator.php' === $short
        && 1 === preg_match('/SET `\' \. \$column \. \'` = NOW\(\)/', $window)
    ) {
        // The column is a parameter: every caller must name a stamp column.
        preg_match_all('/_stampCycle\(\$StorageNodes, \'([A-Za-z]+)\'\)/', $src, $calls);
        if (count($calls[1]) > 0 && [] === array_diff($calls[1], ['ngmSyncCycleStart', 'ngmSyncCycleEnd'])) {
            continue;
        }
        $fail[] = 'FOGReplicator::_stampCycle is called with a column that is not a sync stamp';
        continue;
    }
    if ('web/src/Service/MasterPin.php' === $short
        && false !== strpos($window, 'SET `ngmTlsPin`')
    ) {
        // Only after the node branch has returned.
        $before = substr($src, 0, $at);
        $gate = strrpos($before, 'onStorageNodeInstall()');
        if (false !== $gate && 1 === preg_match('/return\b[^;]*;\s*\}/', substr($before, $gate))) {
            continue;
        }
        $fail[] = 'MasterPin writes ngmTlsPin without the storage node return before it';
        continue;
    }
    $fail[] = "$short writes nfsGroupMembers";
}
// The stamp writer is what the allowance names: it must still exist.
$rep = (string)file_get_contents($root . '/web/src/Service/FOGReplicator.php');
if (1 !== preg_match('/function _stampCycle\b/', $rep) || 1 !== preg_match('/ngmSyncCycleStart/', $rep)
    || 1 !== preg_match('/ngmSyncCycleEnd/', $rep)
) {
    $fail[] = 'FOGReplicator::_stampCycle (the sync stamps) is not found';
}
if (count($files) < 20) {
    $fail[] = 'the scan found only ' . count($files) . ' files';
}
if ($fail) {
    fwrite(STDERR, "FAIL:\n  - " . implode("\n  - ", array_unique($fail)) . "\n");
    exit(1);
}
echo 'ok  ' . count($files) . ' files scanned, ' . count($found) . " allowed writes\n";
exit(0);
