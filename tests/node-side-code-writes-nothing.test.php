<?php
/**
 * No node-side code path writes to the database (#2988, ADR 0062; it widens
 * the nfsGroupMembers gate of #2987).
 *
 * A storage node runs the service classes under packages/web/src/Service/,
 * the daemons under packages/service/, the web entry points under
 * packages/web/service/, and the classes they load from packages/web/src/Net,
 * Agent, Boot, TaskHandling and Util. Its database account holds SELECT only. The
 * check reads the source and refuses:
 *  - an INSERT, UPDATE, DELETE or REPLACE statement, or an ORM write (save(),
 *    destroy(), a manager's update()/add()), in those trees, unless the file
 *    is in WRITES with a cap at least as large as its count of writes. An
 *    entry names the writes that follow a NodeWrites::route() (the answer for
 *    the main server and for an older main server) and the reason for each
 *    write that does not. A file of a tree that is not scanned (src/Items and
 *    src/Managers, the ORM of the main server) is out of reach of this test;
 *  - a file with fewer NodeWrites::route() calls than its entry requires;
 *  - a manager method that writes and does not ask NodeWrites first
 *    (ImageVerificationManager, ImageCopyWaitManager, FileHashManager,
 *    SyncStateManager);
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
    'web/src/Service/RemoteImagePick.php' => 'images, remoteImages: the page and the pull pass of the main server pick',
    'web/src/Service/RemoteApply.php' => 'manual export apply: apply() refuses a storage node before opening its write transaction',
    'web/src/Service/RemoteApplySchedule.php' => 'scheduled export apply runs only on the main server',
    'web/src/Service/RemoteHostSnapinApply.php' => 'manual host Snapin apply refuses storage nodes before opening the assignment transaction',
    'web/src/Service/RemoteHostPrinterApply.php' => 'manual host printer Apply rejects storage nodes before writing any assignments',
    'web/src/Service/RemotePrinterCatalog.php' => 'remotePrinters, printers: map() and unlink() refuse a storage node before their transaction; forget() runs in a save of the server page',
    'web/src/Service/RemoteSnapinPick.php' => 'a manual pick and its worker publish only on the main server and local storage master',
    'web/src/Service/WebhookSender.php' => 'webhook tables: the main server sends',
];
/**
 * The files of the widened trees that write: file => [cap, route, reason].
 * `route` true: the file asks NodeWrites::route() before a write that a node
 * can reach. The reason names each write that is not routed. "GAP" marks a
 * write that a node's boot.php can reach and that is not routed yet: it fails
 * on a node's SELECT-only account. No entry is a GAP now.
 */
const WIDENED = [
    // Routed in this round (ADR 0062).
    'web/src/Agent/SoftwareCache.php' => [5, true, 'routed: cacheNode record and restamp'],
    'web/src/Boot/BootMenuBase.php' => [1, true, 'routed: taskBind (the task save)'],
    'web/src/Boot/SecureBootState.php' => [1, true, 'routed: hostBoot (FOS Secure Boot state)'],
    'web/src/Net/TaskBootArm.php' => [4, true, 'arm() routed as bootArm; release() runs in fossecrets.php on the main server'],
    'web/src/Boot/IpxeBootMenu.php' => [13, true, 'routed: hostBoot (arch, Secure Boot state), ipxeLog (the iPXE product record), hostMok (the mok-pending stamp), hostIdentity (the two inventory writes). The six createImagePackage() calls and the product key change need an account that only the main server can check: main server only, login-gated, redirected (every chain that leads to them goes to the main server on a node; the check below)'],
    'web/src/Boot/ClientCapture.php' => [5, false, 'the capture that a person starts in the boot menu: main server only, login-gated, redirected (_capturePost() and the callers of _clientCaptureMenu(); the check below)'],
    'web/src/TaskHandling/TaskingElement.php' => [1, false, 'FOS check-in and error endpoints, main server (web=)'],
    'web/src/TaskHandling/BootToken.php' => [6, true, 'issue() routes as bootToken; issueArchive() creates and logs the hostless archive task on the main server after the authenticated PXE hop'],
    'web/src/TaskHandling/MaintenanceInventory.php' => [4, false, 'admission, proof rotation, grants and terminal readback or expiry are main server only'],
    // Not routed, and the node's web server does not run them: the agent, FOS
    // and the web UI name the main server (web= and the agent address; the
    // node's kernel line points FOS at the main server, FosTlsPin).
    'web/service/diskhealth.php' => [1, false, 'FOS report endpoint, main server (web=)'],
    'web/service/hostinfo.php' => [3, false, 'FOS task endpoint, main server (web=); its arm() call is routed'],
    'web/service/inventory.php' => [1, false, 'FOS report endpoint, main server (web=)'],
    'web/service/perftest.php' => [1, false, 'FOS report endpoint, main server (web=)'],
    'web/service/progress.php' => [2, false, 'FOS report endpoint, main server (web=)'],
    'web/src/TaskHandling/FosProgress.php' => [2, false, 'FOS progress route (/fos/v1/task/progress), main server (web=)'],
    'web/src/TaskHandling/FosScreen.php' => [4, false, 'FOS screen route (/fos/v1/task/screen) and the task page, main server (web=). purge() stops on a node'],
    'web/service/secureboot.report.php' => [2, false, 'FOS report endpoint, main server (web=)'],
    'web/src/TaskHandling/TaskError.php' => [4, false, 'FOS check-in and error endpoints, main server (web=)'],
    'web/src/TaskHandling/TaskQueue.php' => [19, false, 'FOS check-in and check-out on the main server (web=), including pending and decided firmware verification in the task log. Registered firmware checkout refuses storage nodes before ending the task'],
    'web/src/Util/FirmwareAfterDeploy.php' => [3, false, 'the firmware task or schedule after a deploy, and its mark, from TaskQueue, TaskError and TaskScheduler, main server'],
    'web/src/Util/FirmwareCompliance.php' => [3, false, 'the hardware model minimum writer refuses storage nodes before opening the audit transaction'],
    'web/src/Util/FirmwareObservation.php' => [1, false, 'the task observation and its refusal, under a main-server task lock'],
    'web/src/Net/ContentToken.php' => [1, false, 'stores read, report and upload token hashes in hostinfo.php, main server'],
    'web/src/Net/UploadToken.php' => [2, false, 'binds an upload token to an address and marks a later call in hostinfo.php, main server'],
    'web/src/Net/SnapinTransfer.php' => [1, false, 'mint(): the API route that grants a snapin transfer, main server'],
    'web/src/Net/NetworkProfileDbWriter.php' => [1, false, 'the web UI import of a network profile, main server'],
    'web/src/Net/NodeIdentity.php' => [5, false, 'the key rows of nodereport.php and noderegister.php, main server'],
    'web/src/Net/NodeRegisterEndpoint.php' => [4, false, 'noderegister.php, main server'],
    'web/src/Net/NodeReportEndpoint.php' => [1, false, 'nodereport.php, main server'],
    'web/src/Net/NodeReportOps.php' => [8, false, 'nodereport.php, main server: the writes a node asks for'],
    'web/src/Net/NodeShares.php' => [4, false, 'main server: nodereport.php, the storage node page, and the share worker, which sends a report on a node (#3818)'],
    'web/src/Net/NodeSshHostKeys.php' => [1, false, 'main server: nodereport.php and maintenance/main_node_key.php (#3995)'],
    'web/src/Net/SshKnownKeys.php' => [12, false, 'main server: FOGSSH and the storage node page. On a node at() reads no table and names no record, so check() and remember() write nothing (ADR 0070; tests/fogssh-host-key.test.php)'],
    'web/src/Net/NodeCreds.php' => [1, false, 'nodereport.php, main server: nodeCreds mints the ngmKey of the asking node (ADR 0063)'],
    'web/src/Boot/FosTlsPin.php' => [1, false, 'nodecert.php, main server: saves the pin of a node'],
    'web/src/Agent/Snapins.php' => [9, false, 'the agent API, main server; markInProgress() runs through ContentEndpoint snapinStart on a node'],
    // The rules that the services, the pages and the endpoints share.
    'web/src/Util/StorePlaces.php' => [3, false, 'main server only: store() and remove() do nothing on a storage node (#4177; tests/store-id.test.php)'],
    'web/src/Util/StoreAttachments.php' => [5, false, 'main server only: run() and attachPool() do nothing on a storage node (#4248; tests/store-attachments-db.test.php)'],
    'web/src/Util/CaptureFacts.php' => [1, false, 'record(): the FOS check-out of a capture, main server'],
    'web/src/Util/SyncNow.php' => [5, false, 'main server: nodereport.php; the replicator and the verify service of a node send the signed operation syncNow (#3848)'],
    'web/src/Util/ImageSource.php' => [8, false, 'handBack() and handBackVerified(): the replicator of the main server (checked below); promote(), landed(), revert(): the FOS check-out and the pull, main server; confirmLanding(), usePrimaryCopy(): the web UI'],
    'web/src/Util/DeployPolicy.php' => [1, false, 'warnIfUnverified(): the task log line of a FOS check-in, main server; the multicast daemon passes no task'],
    'web/src/Util/ImageIntegrity.php' => [2, false, 'request(): the web UI and the REST API, main server'],
    'web/src/Util/ImageGenerations.php' => [4, false, 'restore(): the web UI and the REST API, main server'],
    'web/src/Util/StoragePaths.php' => [12, false, 'schema, node registration and maintenance, queue target lifecycle on the main server; the fence and the new pool of an image that moves (ImageMoveJob); changePool() (its two updates count since they have backticks), changeDefault(), assignImage() and removePool() refuse a storage node'],
    'web/src/Util/StoredSecret.php' => [2, false, 'the sweep: the schema updater, plugin installs and the REST API, main server'],
    'web/src/Util/HardwareModelAssignment.php' => [1, false, 'the inventory reports of FOS and the agent API, main server'],
    'web/src/Util/WimImport.php' => [1, false, 'the image page and the API, main server'],
    'web/src/Util/WimEdition.php' => [2, false, 'the image page and the API, main server'],
    'web/src/Util/ImageStores.php' => [1, false, 'edit(): the Image Stores page and the API, main server (#4248)'],
    'web/src/Util/StoreMinimum.php' => [1, false, 'main server only: the image store and storage node pages, the API, and StoreAttachments (#4248)'],
    'web/src/Util/ImageEngineChange.php' => [4, false, 'the image page and the API, main server'],
    'web/src/Util/ImageEngineJob.php' => [10, false, 'the image page, the API and the FOGFileDeleter service, main server'],
    'web/src/Util/ImageMoveJob.php' => [3, false, 'the image page and the FOGFileDeleter service; each entry refuses a storage node or does nothing there'],
    'web/src/Util/PeerExportOrigin.php' => [1, true, 'admin ownership confirmation, refused when NodeWrites is active'],
    // The fog-client agent API: its server address is the main server.
    'web/src/Agent/DirectoryFacts.php' => [1, false, 'the agent API, main server'],
    'web/src/Agent/DirectoryJoin.php' => [2, false, 'the agent API, main server'],
    'web/src/Agent/DirectoryPlacementIntent.php' => [1, false, 'the agent API, main server'],
    'web/src/Agent/DirectoryPlacement.php' => [1, false, 'the agent API, main server'],
    'web/src/Agent/DirectoryRejoin.php' => [1, false, 'the agent API, main server'],
    'web/src/Agent/Enrollment.php' => [18, false, 'the agent API, main server'],
    'web/src/Agent/InventoryFacts.php' => [1, false, 'the agent API, main server'],
    'web/src/Agent/NetworkFacts.php' => [2, false, 'the agent API, main server'],
    'web/src/Agent/PrinterFacts.php' => [3, false, 'the agent API, main server'],
    'web/src/Agent/PrinterSet.php' => [1, false, 'the agent API, main server'],
    'web/src/Agent/Releases.php' => [4, false, 'the agent API, main server'],
    'web/src/Agent/ReportedName.php' => [1, false, 'the agent API, main server'],
    'web/src/Agent/Seat.php' => [9, false, 'the agent API, main server'],
    'web/src/Agent/SecureBootFacts.php' => [1, false, 'the agent API, main server'],
    'web/src/Agent/SoftwareFacts.php' => [2, false, 'the agent API, main server'],
    'web/src/Agent/SoftwareSet.php' => [1, false, 'the agent API, main server'],
    'web/src/Agent/State.php' => [2, false, 'the agent API, main server'],
    'web/src/Agent/Token.php' => [2, false, 'the agent API, main server'],
    'web/src/Agent/UserSessions.php' => [7, false, 'the agent API, main server'],
    'web/src/Agent/WakeRelay.php' => [3, false, 'the agent API, main server'],
    // Registration runs only in service/auto.register.php and service/man.hostexists.php:
    // FOS endpoints, and FOS names the main server (web=). No boot.php path builds it.
    'web/src/Boot/Registration.php' => [15, false, 'FOS endpoints auto.register.php and man.hostexists.php, main server (web=); boot.php never builds it'],
    // HostReplace runs only in service/replacehost.php, a FOS endpoint (#3049).
    'web/src/Boot/HostReplace.php' => [4, false, 'FOS endpoint replacehost.php, main server (web=); boot.php never builds it'],
];

$files = [];
foreach ([
    $root . '/web/src/Service',
    $root . '/service',
    $root . '/web/service',
    $root . '/web/src/Net',
    $root . '/web/src/Agent',
    $root . '/web/src/Boot',
    $root . '/web/src/TaskHandling',
    $root . '/web/src/Util',
] as $tree) {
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
$write = '/\b(?:INSERT\s+(?:IGNORE\s+)?INTO|UPDATE\s+`|DELETE\s+FROM|REPLACE\s+INTO)|->\s*(?:save|destroy)\s*\(\)|Manager\(\)\)?\s*->\s*(?:update|add|delete)\s*\(|deletemass\s*\(|(?:->|::)\s*(?:createImagePackage|addMAC|addPendMAC|addUnreservedMacs|addSnapin|setAD|taskCheckIn|expireTaskCheckin|leaveMulticastSession|recordState|recordStates|addCapturedSize)\s*\(/i';
// The methods of src/Items that save, as a write: the call is a write at its
// call site, not only inside the model (which the scan does not read).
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
    if (isset(WIDENED[$short])) {
        list($cap, $mustRoute) = WIDENED[$short];
        if ($n > $cap) {
            $fail[] = "$short holds $n writes, more than the $cap on its WIDENED entry";
        }
        $routes = substr_count((string)$code, 'NodeWrites::route') + substr_count((string)$code, 'NodeWrites::active');
        if ($mustRoute && $routes < 1) {
            $fail[] = "$short is listed as routed and never asks NodeWrites::route()";
        }
        continue;
    }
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
            || 1 !== preg_match('/\$onNode = NodeWrites::active\(\);/', $src)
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
foreach (array_merge(array_keys(ROUTED), array_keys(MASTER_ONLY), array_keys(WIDENED)) as $short) {
    if (!isset($counts[$short])) {
        $fail[] = "$short is on the allowlist but holds no write; remove it from the list";
    }
}

// The managers a node calls: each method that writes asks NodeWrites first.
foreach ([
    'web/src/Managers/ImageVerificationManager.php',
    'web/src/Managers/ImageCopyWaitManager.php',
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
        if ('write' === $name) {
            continue;
        }
        // forgetUnder() is called only by FileDeleter (#3007), listed in
        // MASTER_ONLY: its rows are the main server's to clear. FileDeleter
        // still starts on a node until #2998 stops it there; this DELETE then
        // fails on the SELECT-only account and returns 0, changing nothing.
        if ('forgetUnder' === $name
            && 'web/src/Managers/FileHashManager.php' === $short
        ) {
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
// The hand-back of an image writes imageGroupAssoc, which no node may: each of
// its two callers is a replicator pass that a storage node install leaves first.
$svc = (string)file_get_contents($root . '/web/src/Service/FOGService.php');
if (1 !== substr_count($svc, 'ImageSource::handBack(')
    || 1 !== preg_match('/&& static::onStorageNodeInstall\(\)\s*\) \{[^{}]*\} elseif \(\$branchHubGroupID > 0\s*&& ImageSource::handBack\(/', $svc)
) {
    $fail[] = 'FOGService calls ImageSource::handBack() without the storage-node gate before it';
}
if (1 !== substr_count($fr, 'ImageSource::handBackVerified(')
    || 1 !== preg_match('/function _handBackVerified\(\)\s*\{[^{}]*self::isStorageNodeInstall\(\)\) \{\s*return;/', $fr)
) {
    $fail[] = 'FOGReplicator::_handBackVerified() does not return first on a storage node install';
}
foreach ($files as $file) {
    if (!in_array(basename($file), ['ImageSource.php', 'FOGService.php', 'FOGReplicator.php'], true)
        && 1 === preg_match('/ImageSource::handBack(?:Verified)?\(/', (string)file_get_contents($file))
    ) {
        $fail[] = substr($file, strlen($root) + 1) . ' hands an image back and is not a gated caller';
    }
}
// The web paths a node serves ask the main server by operation name.
foreach ([
    'web/src/Net/ContentEndpoint.php' => ["'op' => 'snapinStart'"],
    'web/src/Boot/BootMenuBase.php' => ["'op' => 'taskBind'"],
    'web/src/Net/TaskBootArm.php' => ["'op' => 'bootArm'"],
    'web/src/Boot/IpxeBootMenu.php' => [
        "'arch' => \$raw", "'sbstate' => \$state", "'op' => 'ipxeLog'", "'op' => 'hostMok'",
        "'op' => 'hostIdentity', 'host' => \$hostID, 'create' => true",
        "'op' => 'hostIdentity', 'host' => \$hostID, 'create' => false",
    ],
    'web/src/TaskHandling/BootToken.php' => ["'op' => 'bootToken'"],
] as $short => $needles) {
    $src = (string)file_get_contents($root . '/' . $short);
    foreach ($needles as $needle) {
        if (false === strpos($src, $needle)) {
            $fail[] = "$short does not route $needle through NodeWrites";
        }
    }
}
// The writes of the boot menu that follow a sign-in (a tasking, a product key)
// need an account only the main server can check. On a node, every chain that
// leads to them goes to the main server (IpxeBootMenu::_bootChain()). Each
// createImagePackage() caller is "main server only: login-gated, redirected":
// it is in this list, and each of its callers is a login or PIN entry point.
$menu = (string)file_get_contents($root . '/web/src/Boot/IpxeBootMenu.php');
$menuCode = (string)preg_replace('#/\*.*?\*/#s', '', $menu);
$menuCode = (string)preg_replace('#^\s*(//|\*|\#).*$#m', '', $menuCode);
/**
 * The method that holds a byte offset of the class source.
 *
 * @param string $code   the source
 * @param int    $offset the offset
 *
 * @return string
 */
$methodAt = static function (string $code, int $offset): string {
    $head = substr($code, 0, $offset);
    return 0 < preg_match_all('/\n    (?:public|private|protected) (?:static )?function (\w+)/', $head, $m)
        ? end($m[1])
        : '';
};
// main server only: login-gated, redirected.
$mainOnly = [
    '_sessFind' => ['sesscheck'],
    'sesscreate' => ['_sessFind'],
    'multijoin' => ['_sessFind', 'bootPin'],
    'deployImagePin' => ['bootPinImage'],
    '_firmwareTasking' => ['verifyCreds'],
    'setTasking' => ['verifyCreds', '_selectPxeDeploy'],
    '_startPxeArchive' => ['bootPinImage', '_selectPxeDeploy'],
    '_selectPxeDeploy' => ['verifyCreds'],
    '_queueHostlessArchive' => ['_startPxeArchive'],
    '_clientCaptureMenu' => ['verifyCreds'],
];
preg_match_all('/->\s*createImagePackage\s*\(/', $menuCode, $calls, PREG_OFFSET_CAPTURE);
if (6 !== count($calls[0])) {
    $fail[] = 'IpxeBootMenu has an unexpected number of createImagePackage() calls';
}
foreach ($calls[0] as $call) {
    $in = $methodAt($menuCode, $call[1]);
    if (!isset($mainOnly[$in])) {
        $fail[] = "IpxeBootMenu::$in() calls createImagePackage() and is not main server only: login-gated, redirected";
    }
}
foreach ($mainOnly + ['sesscheck' => []] as $name => $callers) {
    preg_match_all('/(?:->|self::)\s*' . preg_quote($name, '/') . '\s*\(/', $menuCode, $uses, PREG_OFFSET_CAPTURE);
    foreach ($uses[0] as $use) {
        $in = $methodAt($menuCode, $use[1]);
        $allowed = $mainOnly[$name] ?? ['verifyCreds'];
        if ($in !== $name && !in_array($in, $allowed, true)) {
            $fail[] = "IpxeBootMenu::$name() is called from $in(), which is not a login or PIN entry point";
        }
    }
}
// The redirect itself: the chain helper, the login-item label and the callers.
if (1 !== preg_match('/function _bootChain\(.*?_loginToMain\(\).*?\$\{boot-url\}\/service/s', $menuCode)
    || 1 !== preg_match('/function _loginToMain\(\)\s*\{\s*return NodeWrites::active\(\)/', $menuCode)
    || false === strpos($menuCode, "'goto bootlogin'")
    || false === strpos($menuCode, ':bootlogin')
    || substr_count($menuCode, '$this->_bootChain(true)') < 4
    // The hidden menu login, the product key form and the session join.
    || 3 > preg_match_all('/[\]\)],\n\s+true,\n\s+true\n/', $menuCode)
) {
    $fail[] = 'IpxeBootMenu does not send its login chains to the main server on a storage node';
}
if (1 !== preg_match('/function _capturePost\(.*?_chainParams\(array_merge\(.*?\], \$params\), true, true\);/s', $menuCode)) {
    $fail[] = 'IpxeBootMenu::_capturePost() does not send the capture menu to the main server';
}
if (false !== strpos($menuCode, 'set it from the main server')) {
    $fail[] = 'IpxeBootMenu::keyset() still refuses on a node: the key hop goes to the main server instead';
}
$bootToken = (string)file_get_contents($root . '/web/src/TaskHandling/BootToken.php');
if (1 !== preg_match('/function issueArchive\([^{}]+\{\s*\$mac = [^;]+;\s*if \(NodeWrites::active\(\) \|\|/', $bootToken)) {
    $fail[] = 'BootToken::issueArchive() does not refuse on a storage node before writing';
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
