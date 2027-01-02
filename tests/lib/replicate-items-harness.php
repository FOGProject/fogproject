<?php
/**
 * The shared harness of the replicateItems() tests for sync items (#2336).
 *
 * It lifts the REAL replicateItems() and its helpers out of FOGService, and
 * the real listing and probe methods out of FOGFTP, into namespace FOGTest.
 * It stubs only the outside world: the route lookups, the HTTP probes and
 * the lftp launch. The FTP connection is the caller's: it passes the members
 * of the Ftp class (connect(), rawlist(), size(), delete(), lastFailure()),
 * as a stub or as a real connection, and the real FOGFTP methods are added
 * to them.
 *
 * Used by tests/replicate-items-sync-listing.test.php and
 * tests/replicate-items-sync-paths-refused.test.php.
 */

require_once __DIR__ . '/fog-test-harness.php';
require_once __DIR__ . '/file-hash-fakes.php';

/**
 * Defines the FOGTest classes for a replicateItems() test.
 */
final class ReplicateItemsHarness
{
    /**
     * The START_FAILED_* constant declarations of FOGService, as PHP source.
     *
     * Read from the real file, so a stub class carries the real values.
     *
     * @return string
     */
    public static function startFailureConsts()
    {
        $src = file_get_contents(
            dirname(__DIR__, 2) . '/packages/web/src/Service/FOGService.php'
        );
        preg_match_all("/^    const START_FAILED_\\w+ = '[a-z]+';$/m", $src, $m);
        return implode("\n", $m[0]) . "\n";
    }

    /** @var string a node record's ngmTlsPin of the right form */
    const PIN = 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=';

    /** @var array each request of replicaFileInfo(): its query, and 'curl' => its options */
    public static $asked = [];

    /**
     * Answers the HTTP requests of the real replicaFileInfo(). The caller
     * defines FOG_PKI_DIR before it boots, and makes the key of this node.
     *
     * @param callable $answer fn(int $nodeID, string $path): [status, body];
     *                         status 0 is a target that does not answer. A
     *                         string answer names a file, which is confirmed.
     *
     * @return void
     */
    public static function serveReplicas(callable $answer)
    {
        self::$asked = [];
        \FOG\Service\ImagePull::$fetcher = static function (string $url, array $options, callable $onBody) use ($answer): array {
            parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
            self::$asked[] = $query + ['curl' => $options];
            $reply = $answer((int)$query['nodeid'], (string)$query['path']);
            if (is_string($reply)) {
                $reply = [200, (string)json_encode(['size' => (int)filesize($reply), 'sha256' => hash_file('sha256', $reply)])];
            }
            $errno = 0 === $reply[0] ? 7 : ($onBody($reply[1], $reply[0]) ? 0 : 23);
            return ['status' => $reply[0], 'error' => '', 'errno' => $errno, 'headers' => []];
        };
    }

    /**
     * Defines FOGTest\Route, StorageNode, UrlRequests, Item, Ftp and Svc.
     *
     * Svc::startTasking() keeps each lftp command: as one string in
     * $started (the argv, a newline, then the stdin text, #2392), as the
     * argv in $startedArgv and as the stdin text in $startedStdin.
     * syncLocalFiles() counts its calls, so a runaway recursion ends in an
     * exception a check can report.
     *
     * @param string $ftpMembers PHP source of the Ftp members that stand for
     *                           the server. It declares `public $_link`,
     *                           which realDir() reads.
     * @param bool   $realGuard  True to run the real _transferRunning() on
     *                           the procRef that startTasking() fills, so a
     *                           second transfer under the same key reads as
     *                           still running. False stubs it to "none".
     *
     * @return void
     */
    public static function load($ftpMembers, $realGuard = false)
    {
        $consts = self::startFailureConsts();
        $root = dirname(__DIR__, 2) . '/packages/web/src';
        $service = $root . '/Service/FOGService.php';
        $base = $root . '/Base/FOGBase.php';
        $ftp = $root . '/Net/FOGFTP.php';
        $svcBody = FogTestHarness::liftMethod($service, 'replicateItems')
            . FogTestHarness::liftMethod($service, 'mayChangeTarget')
            // The signed question about a managed copy (ADR 0063, D15): the
            // test answers its HTTP request with serveReplicas().
            . FogTestHarness::liftMethod($service, 'replicaFileInfo')
            . FogTestHarness::liftMethod($service, 'globrecursive')
            . str_replace(
                "{\n        \$dir =",
                "{\n        if (++self::\$syncCalls > 50) { throw new \\RuntimeException('runaway recursion'); }\n        \$dir =",
                FogTestHarness::liftMethod($service, 'syncLocalFiles')
            )
            . FogTestHarness::liftMethod($service, '_markImageDue')
            . FogTestHarness::liftMethod($service, '_sourceFailed')
            // The IMAGEVERIFYREPAIR guards (#2429, phase 4).
            . FogTestHarness::liftMethod($service, '_markImageRepairing')
            . FogTestHarness::liftMethod($service, '_repairEnabled')
            . FogTestHarness::liftMethod($service, '_sourceVerified')
            . FogTestHarness::liftMethod($service, 'copyConfirmed')
            . FogTestHarness::liftMethod($service, '_repairCapReached')
            // How the last copy of an image ended (#4439).
            . FogTestHarness::liftMethod($service, '_imageCopyEnded')
            . FogTestHarness::liftMethod($service, '_imageCopyOver')
            . FogTestHarness::liftMethod($service, '_forgetFailedCopy')
            . FogTestHarness::liftMethod($service, 'cleanupProcList')
            // How the last copy of a sync item or a snapin ended (#4453).
            . FogTestHarness::liftMethod($service, '_takeSyncCopy')
            . FogTestHarness::liftMethod($service, '_recordSyncState')
            . FogTestHarness::liftMethod($service, '_verifyPassSeconds')
            // The audit rows of the replicator (#2429, ADR 0021).
            . FogTestHarness::liftMethod($service, 'auditRepairStarted')
            . FogTestHarness::liftMethod($service, '_nodeLabel')
            . FogTestHarness::liftMethod($service, '_auditImage')
            . FogTestHarness::liftMethod($service, '_auditImageOnce')
            . FogTestHarness::liftMethod($service, '_auditForget')
            . FogTestHarness::liftMethod($service, '_lftpQuote')
            . FogTestHarness::liftMethod($service, '_transferLogName')
            . FogTestHarness::liftMethod($service, 'runAsRefusal')
            // The environment of the commands of StoreProof (#4248).
            . FogTestHarness::liftMethod($service, '_runAsEnv')
            . FogTestHarness::liftMethod($base, 'storageNodeItem')
            . FogTestHarness::liftMethod($base, 'noteUnusableNode')
            . ' private static $_unusableNodes = [];'
            . FogTestHarness::liftMethod($base, 'fastmerge')
            . FogTestHarness::liftMethod($base, 'getFilesize')
            . FogTestHarness::liftMethod($base, 'getHash')
            . FogTestHarness::liftMethod($base, 'urlHost')
            . FogTestHarness::liftMethod($base, 'byteconvert');
        $ftpBody = '';
        foreach ([
            'listrecursive',
            '_listFrom',
            'realDir',
            'hasSymlinkIn',
            '_symlinkBelow',
            '_probeList',
            '_readFolder',
            'exists',
            '_listName',
            '_listParts',
        ] as $method) {
            $ftpBody .= FogTestHarness::liftMethod($ftp, $method);
        }
        $ftpBody = str_replace('FOGCore::', 'Svc::', $ftpBody);

        // replicateItems() compares whole-file hashes through FileHashCache
        // (#2429). The real class runs on an in-memory table, so a test
        // seeds a row or lets the real hashing fill it.
        FileHashFakes::install();
        require_once $root . '/Service/FileHashCache.php';

        $code = "namespace FOGTest;\n"
            . "use FOG\\Audit\\Audit;\n"
            . "use FOG\\Items\\SyncPath;\n"
            . "use FOG\\Boot\\FosTlsPin;\n"
            . "use FOG\\Net\\ContentEndpoint;\n"
            . "use FOG\\Net\\ContentToken;\n"
            . "use FOG\\Net\\NodeIdentity;\n"
            . "use FOG\\Service\\FileHashCache;\n"
            . "use FOG\\Service\\ImagePull;\n"
            . "use FOG\\Service\\NodeWrites;\n"
            . "use FOG\\Util\\ImageArchiveStore;\n"
            . "use FOG\\Util\\StoreProof;\n"
            . "use FOG\\Util\\SyncPathRules;\n";
        // FOGTest\ftp_chdir() and ftp_pwd() call chdirStub() and pwdStub()
        // on the link, so the real realDir() runs on the stub.
        $code .= "function ftp_chdir(\$link, \$path) { return method_exists(\$link, 'chdirStub') && \$link->chdirStub(\$path); }\n"
            . "function ftp_pwd(\$link) { return \$link->pwdStub(); }\n"
            . "class Route {\n"
            . "    public static \$nodes = [];\n"
            // $items: the rows getList('image', ...) answers (#2961). $filter:
            // true to apply the storagegroupID and isMaster filters of a node
            // list, as the real router does; off, every node is answered.
            . "    public static \$items = [];\n"
            . "    public static \$filter = false;\n"
            . "    public static function getList(\$c, \$f) {\n"
            . "        if ('image' === \$c) { return self::\$items; }\n"
            . "        \$out = array_values(self::\$nodes);\n"
            . "        if (!self::\$filter) { return \$out; }\n"
            . "        return array_values(array_filter(\$out, function (\$n) use (\$f) {\n"
            . "            if (isset(\$f['storagegroupID']) && !in_array(\$n->storagegroupID, (array)\$f['storagegroupID'])) { return false; }\n"
            . "            if (!empty(\$f['isMaster']) && !\$n->isMaster) { return false; }\n"
            . "            return true;\n"
            . "        }));\n"
            . "    }\n"
            . "    public static function getItem(\$c, \$id) {\n"
            . "        if ('storagegroup' === \$c) { return (object)['id' => \$id, 'name' => 'Group' . \$id]; }\n"
            . "        return self::\$nodes[\$id] ?? null;\n"
            . "    }\n"
            . "}\n"
            // The due mark of a recopied image (#2429): the SQL runs in
            // tests/image-integrity-db.test.php.
            . "class ImageVerificationManager {\n"
            . "    public static \$due = [];\n"
            // The Failed rows of the source (#2429): "imageID|nodeID" => the
            // generation of a stored Failed. The SQL runs in
            // tests/image-integrity-db.test.php.
            . "    public static \$failed = [];\n"
            . "    public function sourceFailed(\$i, \$n, \$g) { return self::\$real ? self::\$real->sourceFailed(\$i, \$n, \$g) : (self::\$failed[\$i . '|' . \$n] ?? null) === \$g; }\n"
            // Mark and delete calls in the order they ran: a test's FTP stub
            // pushes 'delete' here, markDue() and markRepairing() push 'mark'.
            . "    public static \$events = [];\n"
            . "    public function markDue(\$imageID, \$nodeID) { self::\$due[] = [\$imageID, \$nodeID]; self::\$events[] = 'mark'; }\n"
            // IMAGEVERIFYREPAIR (#2429, phase 4): each markRepairing() call,
            // and the attempts of a node: "imageID|nodeID" => count at the
            // generation of the test. The SQL runs in
            // tests/image-integrity-db.test.php.
            . "    const REPAIR_MAX_ATTEMPTS = 3;\n"
            // The real rule of an open repair (#4439).
            . "    const OPEN_REPAIR_STATES = " . var_export(\FOG\Managers\ImageVerificationManager::OPEN_REPAIR_STATES, true) . ";\n"
            . FogTestHarness::liftMethod($root . '/Managers/ImageVerificationManager.php', 'isOpenRepair')
            . FogTestHarness::liftMethod($root . '/Managers/ImageVerificationManager.php', 'isRepairOpen')
            . "    public static \$repairing = [];\n"
            . "    public static \$attempts = [];\n"
            // "imageID|nodeID" => true for a row of an older generation: the
            // mark is the distribution of a capture, not a repair (the real
            // answer comes from the SQL, tested in image-integrity-db).
            . "    public static \$distribute = [];\n"
            // $counted: the $count argument of each $repairing entry (#4321).
            . "    public static \$counted = [];\n"
            // $ended: the $ended argument of each $repairing entry (#4439).
            . "    public static \$ended = [];\n"
            . "    public function markRepairing(\$imageID, \$nodeID, \$generation = null, \$count = true, \$ended = true) { self::\$counted[] = \$count; self::\$ended[] = \$ended; self::\$repairing[] = [\$imageID, \$nodeID, \$generation]; self::\$events[] = 'mark'; return \$count && empty(self::\$distribute[\$imageID . '|' . \$nodeID]); }\n"
            . "    public function repairAttempts(\$i, \$n, \$g) { return self::\$attempts[\$i . '|' . \$n] ?? 0; }\n"
            // The recorded state of a copy, 'imageID|nodeID' => state. By
            // default a copy is Failed at generation 3 (the test item's).
            . "    public static \$rows = [];\n"
            // 'imageID|nodeID' => the ivRequested of the row.
            . "    public static \$requested = [];\n"
            . "    public static \$generation = 3;\n"
            // 'imageID|nodeID' => the ivLastSuccessGeneration of the row.
            . "    public static \$lastSuccess = [];\n"
            // 'imageID|nodeID' => the ivRepairAt of the row.
            . "    public static \$repairAt = [];\n"
            // Why an image is not copied to a node (#3834): each call. A test
            // with a database sets $real to the real manager; its rows are
            // then read and written.
            . "    public static \$real = null;\n"
            . "    public static \$refused = [];\n"
            . "    public static \$cleared = [];\n"
            . "    public function markRefused(int \$i, int \$n, string \$r, bool \$e = true) { self::\$refused[] = [\$i, \$n, \$r]; return self::\$real ? self::\$real->markRefused(\$i, \$n, \$r, \$e) : 1; }\n"
            . "    public function isRefused(int \$i, int \$n): bool { return self::\$real && self::\$real->isRefused(\$i, \$n); }\n"
            . "    public function clearRefused(int \$i, int \$n, ?bool \$is = null) { self::\$cleared[] = [\$i, \$n]; return self::\$real ? self::\$real->clearRefused(\$i, \$n, \$is) : 0; }\n"
            . "    public function currentRow(\$i, \$n) { if (self::\$real) { return self::\$real->currentRow(\$i, \$n); } return ['state' => self::\$rows[\$i . '|' . \$n] ?? 'failed', 'generation' => self::\$generation, 'requested' => self::\$requested[\$i . '|' . \$n] ?? 0, 'lastSuccessGeneration' => self::\$lastSuccess[\$i . '|' . \$n] ?? 0, 'repairAt' => self::\$repairAt[\$i . '|' . \$n] ?? null, 'repairAttempts' => self::\$attempts[\$i . '|' . \$n] ?? 0]; }\n"
            . "}\n"
            // The waits of an image for a node (#4190): each call, and the row
            // it leaves, 'imageID|nodeID' => the reason code. The SQL runs in
            // tests/image-copy-wait-db.test.php. $fail is what a write
            // answers instead: false, or an exception to throw.
            . "class ImageCopyWaitManager {\n"
            . "    public static \$calls = [];\n"
            . "    public static \$rows = [];\n"
            . "    public static \$fail = null;\n"
            . "    private static function _answer() { if (self::\$fail instanceof \\Throwable) { throw self::\$fail; } return self::\$fail ?? 1; }\n"
            . "    public static function reasonText(string \$c): ?string { return \\FOG\\Managers\\ImageCopyWaitManager::reasonText(\$c); }\n"
            . "    public function store(int \$i, int \$n, string \$c) { self::\$calls[] = [\$i, \$n, \$c]; self::\$rows[\$i . '|' . \$n] = \$c; return self::_answer(); }\n"
            . "    public function clear(int \$i, int \$n) { self::\$calls[] = [\$i, \$n, null]; unset(self::\$rows[\$i . '|' . \$n]); return self::_answer(); }\n"
            . "}\n"
            // The verified copy of the source and the capture and deploy
            // queries (#2429, phase 4): what each one answers is set by the
            // test. Their SQL and task queries run elsewhere.
            // The Storage Sync states (schema 533): each record() call, and the
            // row it leaves, 'kind|itemID|nodeID' => [state, message]. The SQL
            // runs in tests/sync-state-manager.test.php. A test sets $fail to
            // make the write throw.
            . "class SyncStateManager {\n"
            . "    public static \$calls = [];\n"
            . "    public static \$rows = [];\n"
            . "    public static \$fail = false;\n"
            . "    public function record(string \$kind, int \$itemID, int \$nodeID, string \$state, string \$message = '') {\n"
            . "        if (self::\$fail) { throw new \\RuntimeException('state table is gone'); }\n"
            . "        self::\$calls[] = [\$kind, \$itemID, \$nodeID, \$state, \$message];\n"
            . "        self::\$rows[\$kind . '|' . \$itemID . '|' . \$nodeID] = [\$state, \$message];\n"
            . "    }\n"
            . "}\n"
            . "class DeployPolicy {\n"
            . "    public static \$verified = [];\n"
            . "    public static function nodeStates(\$imageID, array \$ids) {\n"
            . "        \$out = [];\n"
            . "        foreach (\$ids as \$id) { \$out[\$id] = ['verified' => !empty(self::\$verified[\$imageID . '|' . \$id]), 'state' => 'x']; }\n"
            . "        return \$out;\n"
            . "    }\n"
            . "}\n"
            . "class ImageIntegrity {\n"
            . "    const FAILED = '" . \FOG\Util\ImageIntegrity::FAILED . "';\n"
            . "    const VERIFIED = '" . \FOG\Util\ImageIntegrity::VERIFIED . "';\n"
            . "    const PENDING = '" . \FOG\Util\ImageIntegrity::PENDING . "';\n"
            . "    const UNAVAILABLE = '" . \FOG\Util\ImageIntegrity::UNAVAILABLE . "';\n"
            . "    const REQUESTED = " . \FOG\Util\ImageIntegrity::REQUESTED . ";\n"
            . "    const DUE = " . \FOG\Util\ImageIntegrity::DUE . ";\n"
            . "    public static \$capturing = [];\n"
            . "    public static \$deploying = [];\n"
            . "    public static function isBeingCaptured(\$imageID) { return !empty(self::\$capturing[\$imageID]); }\n"
            . "    public static function isBeingDeployedTo(\$imageID, \$nodeID) { return !empty(self::\$deploying[\$imageID . '|' . \$nodeID]); }\n"
            . "}\n"
            // The other snapin that names the file on a target (#2926): a test
            // sets $owners['<target ip>'] to ['id' => n, 'name' => s]. Each
            // call's arguments land in $calls; $throw makes the check fail.
            // The SQL runs in tests/snapin-replica-owner-db.test.php.
            . "class Snapin {\n"
            . "    public static \$owners = [];\n"
            . "    public static \$calls = [];\n"
            . "    public static \$throw = false;\n"
            . "    public static function replicaOwner(string \$file, int \$id, string \$hash, int \$src, bool \$groupPass, int \$group, string \$ip, string \$path): ?array {\n"
            . "        self::\$calls[] = [\$file, \$id, \$hash, \$src, \$groupPass, \$group, \$ip, \$path];\n"
            . "        if (self::\$throw) { throw new \\RuntimeException('snapins table is gone'); }\n"
            . "        return self::\$owners[\$ip] ?? null;\n"
            . "    }\n"
            . "}\n"
            // The newest-copy rules of an image (#2961, ADR 0060): which
            // groups a capture is pending into, and which group is the
            // source. The SQL runs in tests/image-source-db.test.php. A test
            // sets $pending['<imageID>'] to group ids and $source['<imageID>']
            // to the source group (absent: the sending group is the source).
            // $queue holds answers for pushAllowed() in order, to flip it
            // between the compare and the launch. $asked records each call.
            . "class ImageSource {\n"
            . "    public static \$pending = [];\n"
            . "    public static \$source = [];\n"
            . "    public static \$queue = [];\n"
            . "    public static \$asked = [];\n"
            // The branch sender rules (D6): \$primary is the primary group;
            // the sender is \$source[image] when it is not the primary.
            // \$handBacks records each handBack() call; \$handBackResult is
            // what it answers.
            . "    public static \$primary = 1;\n"
            . "    public static \$handBacks = [];\n"
            . "    public static \$handBackResult = true;\n"
            . "    public static function branchHubGroupID(int \$i, int \$g) { return \$g === (self::\$source[\$i] ?? self::\$primary) && \$g !== self::\$primary ? self::\$primary : 0; }\n"
            . "    public static function isBranchSender(int \$i, int \$g) { return self::branchHubGroupID(\$i, \$g) > 0; }\n"
            . "    public static function sendsToHubOnly(int \$i, int \$from, int \$target) { \$hub = self::branchHubGroupID(\$i, \$from); return \$hub > 0 && \$target !== \$hub; }\n"
            // \$landing[image] = true is the flag at 2 (landing): the real
            // handBack() clears only a 1, so it answers false (the SQL runs
            // in tests/image-source-db.test.php).
            . "    public static \$landing = [];\n"
            // \$stuck[image] is the row stuckLanding() answers (group, name,
            // node, since). Absent: no stuck landing. The SQL runs in
            // tests/image-source-db.test.php.
            . "    public static \$stuck = [];\n"
            . "    public static function stuckLanding(int \$i) { return self::\$stuck[\$i] ?? null; }\n"
            . "    public static function handBack(int \$i, int \$g, int \$gen) { self::\$handBacks[] = [\$i, \$g, \$gen]; return self::\$handBackResult && empty(self::\$landing[\$i]); }\n"
            // \$broken: the pending captures cannot be read. A closure turns it
            // on in front of pushAllowed() (#4582).
            . "    public static \$broken = false;\n"
            . "    public static function pendingCaptureGroupIDs(\$imageID) { if (self::\$broken) { throw new \\RuntimeException('tasks table is gone'); } return self::\$pending[\$imageID] ?? []; }\n"
            . "    public static function pushAllowed(int \$imageID, int \$target, int \$from) {\n"
            . "        self::\$asked[] = [\$imageID, \$target, \$from];\n"
            . "        if (self::\$onFill) { (self::\$onFill)(); }\n"
            . "        self::pendingCaptureGroupIDs(\$imageID);\n"
            . "        if (self::\$queue) { return array_shift(self::\$queue); }\n"
            . "        if (\$from !== (self::\$source[\$imageID] ?? \$from)) { return false; }\n"
            . "        if (self::sendsToHubOnly(\$imageID, \$from, \$target)) { return false; }\n"
            . "        return !in_array(\$target, self::\$pending[\$imageID] ?? [], true);\n"
            . "    }\n"
            // \$onFill runs in front of the answer: a test queues or lands a
            // capture there (#4582). \$generation is the one in the database.
            . "    public static \$onFill = null;\n"
            . "    public static \$generation = 3;\n"
            . "    public static function fillAllowed(int \$i, \$node, string \$path, int \$gen) {\n"
            . "        if (self::\$onFill) { (self::\$onFill)(); }\n"
            . "        return !in_array((int)\$node->storagegroupID, self::pendingCaptureGroupIDs(\$i), true) && \$gen === self::\$generation;\n"
            . "    }\n"
            . "}\n"
            // A node with no cached login reads the node row.
            . "class NodeCredsCache {\n"
            . "    public static function target(int \$id) { return null; }\n"
            // The login a second read gives (#3481): node id => user and
            // pass. The real renew() runs in tests/node-creds-cache.test.php.
            . "    public static \$renewed = [];\n"
            . "    public static \$asked = [];\n"
            . "    public static function renew(int \$id, int \$now) { self::\$asked[] = \$id; return self::\$renewed[\$id] ?? null; }\n"
            . "}\n"
            . "class StorageNode {\n"
            . "    public static function resolveFtpPort(\$p) { return \$p ?: 21; }\n"
            . FogTestHarness::liftMethod($root . '/Items/StorageNode.php', 'plainPath')
            . FogTestHarness::liftMethod($root . '/Items/StorageNode.php', 'pathParts')
            . "}\n"
            // The images inside the folder of another one (#3549): a test
            // sets $paths to image ID => image path; $throw makes the read
            // fail. The real foldersInside() runs on these rows.
            . "class Image {\n"
            . "    public static \$paths = [];\n"
            . "    public static \$throw = false;\n"
            . "    public static \$DB;\n"
            . "    public static function link() { return new self(); }\n"
            . "    public function prepare(\$sql) { if (self::\$throw) { throw new \\RuntimeException('images table is gone'); } return \$this; }\n"
            . "    private \$_id;\n"
            . "    public function execute(array \$ids) { \$this->_id = \$ids[0]; }\n"
            . "    public function fetchAll(\$mode) {\n"
            . "        \$rows = [];\n"
            . "        foreach (self::\$paths as \$id => \$path) { if (\$id !== \$this->_id) { \$rows[] = [\$id, 'image' . \$id, \$path]; } }\n"
            . "        return \$rows;\n"
            . "    }\n"
            . FogTestHarness::liftMethod($root . '/Items/Image.php', 'foldersInside')
            . FogTestHarness::liftMethod($root . '/Items/Image.php', 'insideFolder')
            . FogTestHarness::liftMethod($root . '/Items/Image.php', 'foreignPatterns')
            . FogTestHarness::liftMethod($root . '/Items/Image.php', 'keptPattern')
            . FogTestHarness::liftMethod($root . '/Items/Image.php', 'keptName')
            . "    const ASIDE = \\FOG\\Items\\Image::ASIDE;\n"
            // The images in Recently Deleted (#3834): a test sets $refusal to
            // a function with the arguments of the real method, or to the
            // real method. The rule runs in tests/node-copy-keeps-deleted-
            // items-db.test.php.
            . "    public static \$refusal = null;\n"
            . "    public static function copyRefusal(object \$node, string \$root, string \$path, int \$imageID, ?array \$left, array &\$binNeeds = []): ?string {\n"
            . "        return self::\$refusal ? (self::\$refusal)(\$node, \$root, \$path, \$imageID, \$left, \$binNeeds) : null;\n"
            . "    }\n"
            // A test sets $source to the real isReplicationSource(). Without it,
            // the group of the pass is the one the image is copied from.
            . "    public static \$source = null;\n"
            . "    public static function isReplicationSource(\$groupID, \$imageID) { return self::\$source ? (self::\$source)(\$groupID, \$imageID) : true; }\n"
            . "    public static function refusalText(string \$code, string \$shown): ?string { return \\FOG\\Items\\Image::refusalText(\$code, \$shown); }\n"
            . "}\n"
            // The snapins there, in the same way. $places is the function
            // for the places of a node; the default is its own one.
            . "class StoragePaths {\n"
            . "    public static \$places = null;\n"
            . "    public static function snapinPlaces(object \$node): array {\n"
            . "        return self::\$places ? (self::\$places)(\$node) : [[(int)\$node->storagegroupID, (string)\$node->ip, (string)\$node->snapinpath]];\n"
            . "    }\n"
            . "}\n"
            . "class RecycleBin {\n"
            . "    const OLD_VIEWS = \\FOG\\Items\\RecycleBin::OLD_VIEWS;\n"
            . "    public static \$needing = null;\n"
            // A test sets $naming to the real first question. Without it, a
            // file is in an entry when the test sets $needing.
            . "    public static \$naming = null;\n"
            . "    public static function itemNeedsPath(string \$type, string \$path, array &\$read, bool \$skipLost): bool {\n"
            . "        return self::\$naming ? (self::\$naming)(\$type, \$path, \$read, \$skipLost) : null !== self::\$needing;\n"
            . "    }\n"
            . "    public static function itemNeedingAt(string \$type, string \$path, int \$group, string \$ip, string \$nodePath, array &\$read = [], bool \$skipLost = false): ?array {\n"
            . "        return self::\$needing ? (self::\$needing)(\$type, \$path, \$group, \$ip, \$nodePath, \$read, \$skipLost) : null;\n"
            . "    }\n"
            . "}\n"
            . "class_alias('FOG\\Util\\ImageArchiveStore', 'FOGTest\\ImageArchiveStore');\n"
            . "Image::\$DB = new Image();\n"
            // Nothing answers HTTP, so sizes come from the FTP listing.
            . "class UrlRequests {\n"
            . "    public function isAvailable() { return []; }\n"
            . "    public function process() { return []; }\n"
            . "}\n"
            // An item: its type is what shortName() reports.
            . "class Item {\n"
            . "    public \$type; public \$fields;\n"
            . "    public function __construct(\$type, \$fields) { \$this->type = \$type; \$this->fields = \$fields; }\n"
            . "    public function get(\$f) { return \$this->fields[\$f] ?? ''; }\n"
            . "}\n"
            . "class Ftp {\n"
            . "    public \$username; public \$password; public \$host;\n"
            . $ftpMembers . "\n"
            . $ftpBody . "\n"
            . "}\n"
            . "class Svc {\n"
            . "    public static \$FOGFTP;\n"
            . "    public static \$FOGURLRequests;\n"
            . "    public static \$out = [];\n"
            // A main server: replicateItems() reads the node row for the login (#2998).
            // A test sets \$isNode for a storage node install.
            . "    public static \$isNode = false;\n"
            . "    public static function onStorageNodeInstall() { return self::\$isNode; }\n"
            . "    public static \$syncCalls = 0;\n"
            . "    public \$procRef = [];\n"
            . "    public \$replicaPlacements = [];\n"
            . "    public \$selectedPools = [];\n"
            . "    public static \$replicaPools = [];\n"
            . "    public static \$replicaManifest = [];\n"
            . "    public function replicaSourceManifest(int \$imageID, int \$generation): array { return self::\$replicaManifest; }\n"
            // The pool of an image on a target with too little free space
            // (#4097): a test sets $space to a function of the node ID. The
            // rule runs in tests/storage-pool-minimum-db.test.php.
            . "    public static \$space = null;\n"
            . "    public function copySpaceRefusal(\$image, int \$nodeID): ?array { return self::\$space ? (self::\$space)(\$nodeID) : null; }\n"
            . "    public function imageReplicaPlacement(\$image, \$node, \$local) {\n"
            . "        \$id = (int)\$node->id;\n"
            . "        \$pool = \$this->selectedPools[\$id] ?? self::\$replicaPools[\$id] ?? ['path' => \$node->ftppath, 'ftppath' => \$node->ftppath, 'managed' => false];\n"
            . "        if (false === \$pool) { throw new \\RuntimeException('pool refused'); }\n"
            . "        return \$pool;\n"
            . "    }\n"
            . "    public \$procPipes = [];\n"
            // How each image copy ended (FOGService::\$imageCopies, #4439).
            // Empty it for a restart of the daemon.
            . "    public static \$imageCopies = [];\n"
            // The newest copy of each sync item and snapin, and the statuses
            // that the guard kept (FOGService, #4453).
            . "    private static \$_syncCopies = [];\n"
            . "    private \$_endStatuses = [];\n"
            . "    private \$_masterCopies = [];\n"
            // A "process" is a string tag. It runs until a test gives it an
            // exit code here: tag => code (-1 for one that is not known), or
            // tag => ['signaled' => true, 'exitcode' => code].
            . "    public static \$exits = [];\n"
            . "    public function getProcStatus(\$p) {\n"
            . "        \$end = self::\$exits[\$p] ?? null;\n"
            . "        return (is_array(\$end) ? \$end : ['exitcode' => \$end ?? -1])\n"
            . "            + ['running' => null === \$end, 'signaled' => false, 'pid' => 0];\n"
            . "    }\n"
            // The pass's own transfer log path (FOGService::\$transferLogPath).
            . "    public \$transferLogPath = '';\n"
            . "    public \$binNeeds = [];\n"
            . "    public \$freedCopies = [];\n"
            . "    public \$started = [];\n"
            . "    public \$startedArgv = [];\n"
            . "    public \$startedStdin = [];\n"
            . "    public static function outall(\$s) { self::\$out[] = \$s; }\n"
            . "    public static \$faults = [];\n"
            . "    public static function logFault(\$s) { self::\$faults[] = \$s; }\n"
            // Settings the test sets (IMAGEVERIFYREPAIR, #2429, phase 4).
            . "    public static \$settings = [];\n"
            // The audit sink and the once-only memo (FOGService, #2429): a
            // test sets $auditSink to a callable that keeps the rows.
            . "    public static \$auditSink = null;\n"
            . "    protected static \$auditOnce = [];\n"
            . "    public static function resetAuditMemo() { self::\$auditOnce = []; }\n"
            // Move every first-sighting time in the memo back by $s seconds.
            . "    public static function ageAuditMemo(\$s) { foreach (self::\$auditOnce as \$k => \$v) { if ('|since' === substr(\$k, -6)) { self::\$auditOnce[\$k] = \$v - \$s; } } }\n"
            . "    public static function getSetting(\$k) { return self::\$settings[\$k] ?? ''; }\n"
            . "    public static function shortName(\$o) { return \$o->type; }\n"
            // The seam for the run-as account and setpriv (#2366). A test sets
            // $account to null, or $setpriv to null, to refuse the transfer.
            . "    public static \$account = ['uid' => 4242, 'gid' => 4343, 'name' => 'fakeacct', 'dir' => '/home/fakeacct'];\n"
            . "    public static \$setpriv = '/usr/bin/setpriv';\n"
            . "    protected static function _runAsAccount() { return self::\$account; }\n"
            . "    protected static function _setprivPath() { return self::\$setpriv; }\n"
            // What the storage account cannot read below the item (#3475), or
            // false when the check failed. The real method runs in
            // tests/replicator-unreadable-files.test.php.
            . "    public static \$accountUnreadable = [];\n"
            . "    public static \$accountAsked = [];\n"
            . "    protected static function _unreadableByAccount(\$p, array \$r, \$s) { self::\$accountAsked[] = \$p; return self::\$accountUnreadable; }\n"
            . "    public \$startedRunAs = [];\n"
            . "    public \$startReturn = null;\n"
            // Why a refused start reports (startTasking() sets this):
            // one of the START_FAILED_* constants.
            . $consts . "\n"
            . "    public \$startFailure = '';\n"
            . "    public \$startReason = self::START_FAILED_LOG;\n"
            . ($realGuard
                ? FogTestHarness::liftMethod($service, '_transferRunning')
                : "    public function _transferRunning(\$t, \$n, \$i) { return null; }\n")
            . "    public \$startedLogs = [];\n"
            . "    public function killTasking(\$i, \$t, \$n) { }\n"
            // Each stopTransfers() call (#2961): [type, key, index].
            . "    public \$stopped = [];\n"
            . "    protected function stopTransfers(\$t, \$n, ?int \$i = null) { \$this->stopped[] = [\$t, \$n, \$i]; }\n"
            . "    public function startTasking(\$cmd, \$log, \$i, \$t, \$n, \$runAs = null, \$stdin = null) {\n"
            . "        \$this->startedRunAs[] = \$runAs;\n"
            . "        if (false === \$this->startReturn) { \$this->startFailure = \$this->startReason; return false; }\n"
            . "        \$this->startedLogs[] = \$log;\n"
            . "        \$this->started[] = implode(' ', (array)\$cmd) . (null === \$stdin ? '' : \"\\n\" . \$stdin);\n"
            . "        \$this->startedArgv[] = (array)\$cmd;\n"
            . "        \$this->startedStdin[] = \$stdin;\n"
            . "        \$this->procRef[\$t][\$n][\$i] = 'stub';\n"
            . "    }\n"
            . "    public static \$log = 'x.log';\n"
            . $svcBody . "\n"
            . "}\n";
        eval($code);
    }
}
