<?php
/**
 * No node-side code path writes to the database (#2988, ADR 0061; it widens
 * the nfsGroupMembers gate of #2987).
 *
 * A storage node runs the service classes under packages/web/src/Service/ and
 * the daemons under packages/service/. Its database account holds SELECT
 * only. The check reads the source and refuses:
 *  - an INSERT, UPDATE, DELETE or REPLACE statement, or an ORM write (save(),
 *    destroy(), a manager's update()/add()), in those trees, unless it is in
 *    ROUTED (the direct write that follows NodeWrites::route(), the answer for
 *    the main server and for an older main server) or in MASTER_ONLY (a
 *    daemon that runs on the main server, with the reason);
 *  - a ROUTED file with fewer NodeWrites::route() calls than it has writes;
 *  - a manager method that writes and does not ask NodeWrites first
 *    (ImageVerificationManager, FileHashManager, SyncStateManager);
 *  - the TaskScheduler without its storage-node gate.
 * The test reads the source, so it proves the shape and not the path: a
 * dynamic table name would pass it. The behavior is pinned by
 * node-writes-route-through-master.test.php, task-scheduler-node-writes-
 * nothing.test.php and node-report-writes-ownership.test.php.
 *
 * Usage: php tests/node-side-code-writes-nothing.test.php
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

/** The direct writes that follow a route; file => the writes it may hold. */
const ROUTED = [
    'web/src/Service/MulticastSessionWrites.php' => 6,
    'web/src/Service/FOGReplicator.php' => 2,
    'web/src/Service/MasterPin.php' => 1,
];
/** Daemons that run on the main server; the node account never held a grant on their tables. */
const MASTER_ONLY = [
    'web/src/Service/BootFileProbe.php' => 'bootFileNodes: the main server probes the boot files',
    'web/src/Service/FileDeleter.php' => 'images, snapins: the main server deletes files',
    'web/src/Service/ImageSize.php' => 'images: the main server measures image sizes',
    'web/src/Service/SnapinHash.php' => 'snapins: the main server hashes snapins',
    'web/src/Service/PingHosts.php' => 'hosts: the main server pings hosts',
    'web/src/Service/RemotePull.php' => 'remoteServers, remoteImages: the main server pulls',
    'web/src/Service/WebhookSender.php' => 'webhook tables: the main server sends',
];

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
$write = '/\b(?:INSERT\s+(?:IGNORE\s+)?INTO|UPDATE\s+`|DELETE\s+FROM|REPLACE\s+INTO)|->\s*(?:save|destroy)\s*\(\)|Manager\(\)\)?\s*->\s*(?:update|add|delete)\s*\(|deletemass\s*\(/i';
$counts = [];
$seen = 0;
foreach ($files as $file) {
    $short = substr($file, strlen($root) + 1);
    $src = (string)file_get_contents($file);
    // Comments name statements without running them.
    $code = preg_replace('#/\*.*?\*/#s', '', $src);
    $code = preg_replace('#^\s*(//|\*|\#).*$#m', '', (string)$code);
    $n = (int)preg_match_all($write, (string)$code);
    $seen += $n;
    if (0 === $n) {
        continue;
    }
    $counts[$short] = $n;
    if (isset(ROUTED[$short])) {
        if ($n > ROUTED[$short]) {
            $fail[] = "$short holds $n writes, more than the " . ROUTED[$short] . ' that follow a route';
        }
        $routes = substr_count((string)$code, 'NodeWrites::route') + substr_count((string)$code, 'onStorageNodeInstall()');
        if ($routes < 1) {
            $fail[] = "$short writes and never asks NodeWrites::route() or onStorageNodeInstall()";
        }
        continue;
    }
    if (isset(MASTER_ONLY[$short])) {
        continue;
    }
    if ('web/src/Service/TaskScheduler.php' === $short) {
        // The only write is the single-run flag of a scheduled task, inside
        // the loop the node gate empties.
        if (1 !== preg_match('/foreach \(\$onNode \? \[\] : \$ScheduledTasks->data as \$Task\)/', $src)
            || 1 !== preg_match('/\$onNode = \(bool\)static::onStorageNodeInstall\(\);/', $src)
            || 1 !== preg_match('/if \(!\$onNode\) \{\s*self::outall\(\s*\' \* \'\s*\. _\(\'Checking for tasks that can never run/', $src)
        ) {
            $fail[] = 'TaskScheduler writes and its storage-node gate is gone';
        }
        continue;
    }
    $fail[] = "$short writes to the database ($n statement(s)) and is neither routed nor master-only";
}
// ROUTED and MASTER_ONLY name files that must exist and must write, or the
// allowlist is stale.
foreach (array_merge(array_keys(ROUTED), array_keys(MASTER_ONLY)) as $short) {
    if (!isset($counts[$short])) {
        $fail[] = "$short is on the allowlist but holds no write; remove it from the list";
    }
}

// The managers a node calls: each method that writes asks NodeWrites first.
foreach ([
    'web/src/Managers/ImageVerificationManager.php',
    'web/src/Managers/FileHashManager.php',
    'web/src/Managers/SyncStateManager.php',
] as $short) {
    $src = (string)file_get_contents($root . '/' . $short);
    $parts = preg_split('/\n    (?:public|private|protected) (?:static )?function /', $src);
    array_shift($parts);
    $writers = 0;
    foreach ($parts as $part) {
        $name = strtok($part, '(');
        if (1 !== preg_match('/\b(?:INSERT\s+INTO|UPDATE\s+`|DELETE\s+FROM)/i', $part)) {
            continue;
        }
        $writers++;
        // The private write helper of FileHashManager is called after the
        // routing in store() and flushStores().
        if ('_write' === $name) {
            continue;
        }
        if (false === strpos($part, 'NodeWrites::route') && false === strpos($part, 'NodeWrites::active')) {
            $fail[] = "$short::$name writes without asking NodeWrites first";
        }
    }
    if ($writers < 1) {
        $fail[] = "$short: the scan found $writers writing methods; the extraction is probably broken";
    }
}

// The software cache seams and the stamp ask NodeWrites too.
$sc = (string)file_get_contents($root . '/web/src/Agent/SoftwareCache.php');
if (substr_count($sc, 'NodeWrites::route') < 2) {
    $fail[] = 'SoftwareCache record and restamp do not both ask NodeWrites::route()';
}
$fr = (string)file_get_contents($root . '/web/src/Service/FOGReplicator.php');
if (1 !== preg_match('/NodeWrites::route\(\[\'op\' => \'syncCycle\'/', $fr)) {
    $fail[] = 'FOGReplicator::_stampCycle does not ask NodeWrites::route()';
}
// The multicast daemon reaches the session only through MulticastSessionWrites.
foreach (['web/src/Service/MulticastTask.php', 'web/src/Service/MulticastManager.php'] as $short) {
    $src = (string)file_get_contents($root . '/' . $short);
    $code = (string)preg_replace('#/\*.*?\*/#s', '', $src);
    $code = (string)preg_replace('#^\s*(//|\*|\#).*$#m', '', $code);
    foreach (['->save()', 'claimSender(', '->cancel()', '->complete(', 'MulticastSessionManager()'] as $needle) {
        if (false !== strpos($code, $needle)) {
            $fail[] = "$short calls $needle directly; it must go through MulticastSessionWrites";
        }
    }
}
if (count($files) < 20) {
    $fail[] = 'the scan found only ' . count($files) . ' files';
}
if ($fail) {
    fwrite(STDERR, "FAIL:\n  - " . implode("\n  - ", array_unique($fail)) . "\n");
    exit(1);
}
echo 'ok  ' . count($files) . ' files scanned, ' . $seen . " writes, all routed or master-only\n";
exit(0);
