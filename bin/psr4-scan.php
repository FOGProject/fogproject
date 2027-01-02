<?php
/**
 * Where every FOG class belongs under PSR-4, and whether it is there yet.
 *
 * Commit 0 of docs/composer-psr4-plan.md. This tool owns two things the move
 * needs and nothing else does:
 *
 *   1. The MANIFEST -- current path => target path, derived from the class a
 *      file actually declares rather than from its filename. That derivation
 *      is the move: PSR-4 requires the basename to match the declared name
 *      exactly, and FOG's filenames match it only case-insensitively.
 *   2. The TAXONOMY -- which directory a class lands in. 151 of 202 fall out
 *      of the parent chain with no judgment (a model is `extends
 *      FOGController`, a manager is `extends FOGManagerController`); the
 *      remaining 51 are a hand-filed table below, and it is deliberately a
 *      table in code rather than a convention in prose, so that a class
 *      matching no rule and named in no table FAILS this check instead of
 *      landing somewhere plausible.
 *
 * Scans lib/ AND src/ together, so it stays meaningful before, during and
 * after the move: a class already at its target is reported as done, not as
 * missing. `--check` is therefore a standing invariant, not a one-shot
 * migration gate, and tests/psr4-layout.test.php wires it into the suite the
 * same way tests/namespaced-tree.test.php wires in bin/namespace-fog-classes.php.
 *
 * What --check refuses, and why each one is a silent failure otherwise:
 *
 *   - a file declaring zero or more than one type. PSR-4 cannot address the
 *     second type in a file, so it would resolve only as a side effect of
 *     loading the first.
 *   - a class matching no derivation rule and absent from the table. Left to
 *     a default it lands in a bucket nobody chose.
 *   - two classes whose targets collide case-insensitively. macOS and some
 *     Linux setups are case-insensitive, so one file would silently overwrite
 *     the other during the move.
 *   - two files claiming one basename. Under the multi-root map of Move 1 the
 *     first-listed root wins, which is the readdir-order failure class
 *     tests/autoload-core-wins.test.php exists for. It also has to hold for
 *     the reverse bridge's lowercase map to have a single answer.
 *
 * Usage:
 *   php bin/psr4-scan.php --check      # exit 1 if anything above is true
 *   php bin/psr4-scan.php --manifest   # current<TAB>target, files not yet moved
 *   php bin/psr4-scan.php --buckets    # the taxonomy, with counts
 *
 * @category Tooling
 * @package  FOGProject
 * @author   Tom Elliott <tommygunsster@gmail.com>
 * @license  http://opensource.org/licenses/gpl-3.0 GPLv3
 * @link     https://fogproject.org
 */

/**
 * Never moved, each for its own reason.
 *
 * The two AltoRouter files keep upstream's name, authorship and MIT license
 * (ADR 0013); they are a FORK rather than a vendored copy, so no Packagist
 * swap is coming and the exclusion is permanent.
 *
 * The 46 discovery-named files -- *.page.php, *.hook.php, *.report.php,
 * *.event.php -- are not listed here because they are selected out by
 * extension. Their filenames are a contract with code that walks directories
 * (FOGPageManager::loadPageClasses, EventManager::load) and PSR-4 does not do
 * discovery. They can still take a namespace; see the plan.
 */
const EXCLUDE = [
    'packages/web/lib/router/altorouter.class.php',
    'packages/web/lib/router/altotransformer.class.php',
];

/**
 * Has a home in the taxonomy, but is not moved by THIS work.
 *
 * Empty, and deliberately kept: a class parked here is reported by --check
 * rather than hidden, so a deferral stays a decision someone took rather than
 * a file that got missed.
 *
 * System was the only entry. Its path was hard-wired in 14 shell and git-hook
 * sites here and 3 in FOGProject/fog-workflows -- including fog-version.sh and
 * apply-fog-version.sh, which gate every commit and push in this repository --
 * so it moved after the fog-workflows change could find it either way, per ADR
 * 0009's release-ordering rule. The one consumer that could not be fixed ahead
 * of the move is the FOGUpdater already installed on a beta server, which
 * fetches the old path from raw.githubusercontent.com; see F-49 in
 * docs/refactor-facts.md for why that break was accepted rather than shimmed.
 */
const DEFERRED = [];

/**
 * The 51 classes the parent chain cannot place.
 *
 * Everything else is derived (see RULES). This table is the taxonomy
 * decision itself, and the reason it is code: a class that appears here is a
 * call somebody made, and a class that appears nowhere fails the check.
 *
 * Two boundaries that get re-litigated, recorded so they are not re-argued
 * from scratch:
 *
 *   - Items holds the RECORD, TaskHandling holds the MACHINERY. Task,
 *     TaskLog, TaskState, TaskType, SnapinTask, SnapinJob, ScheduledTask and
 *     MulticastSession are rows and derive into Items on their own.
 *     TaskQueue, TaskError and TaskingElement drive a task and are not rows.
 *   - WakeOnLan is Boot, not Util. It exists to get a host to the point where
 *     the boot menu can answer it -- same subsystem, same lifecycle. Util is
 *     for things belonging to no subsystem at all.
 */
const TABLE = [
    // The class hierarchy itself, plus the constants surface everything reads.
    'FOGBase' => 'Base',
    'FOGCore' => 'Base',
    'FOGController' => 'Base',
    'FOGManagerController' => 'Base',
    'FOGPage' => 'Base',
    // Pure rules for identifying a booting machine by firmware (#198, ADR
    // 0039). Extends nothing on purpose, so RULES cannot place it.
    'SmbiosIdentity' => 'Base',
    'FOGPageManager' => 'Base',
    'FOGPagePost' => 'Base',
    'FOGPageRender' => 'Base',
    // The box and the button of WimReadiness, a trait of two pages (#3670).
    'WimReadinessPage' => 'Base',
    // The page of the client modules, a trait of two pages (#4043).
    'ClientModulesPage' => 'Base',
    'Page' => 'Base',
    'Hook' => 'Base',
    'Event' => 'Base',
    'EventManager' => 'Base',
    'HookManager' => 'Base',
    'Listener' => 'Base',
    'PluginTask' => 'Base',
    'LoadGlobals' => 'Base',
    'System' => 'Base',
    // Base, not Db or Util: it answers a question FOGBase itself has to ask
    // before it can read or write any date at all -- which zone stored values
    // mean -- and it is consulted from storageTimeZone(), which is on the
    // boot path. It reads one table, but so does every model; what makes it
    // Base is who depends on it.
    'StorageEpoch' => 'Base',
    // Bases of their own derived buckets.
    'FOGClient' => 'Client',
    'FOGService' => 'Service',
    // The sha256 cache of a node's own files (#2429). Static, no parent, so no
    // RULES ancestry rule can place it. Service: the replicator and the image
    // verification service are its callers.
    'FileHashCache' => 'Service',
    // The cluster-wide slots of image verification (#2429): named database
    // locks, static, and it extends FOGBase only for the database handle, so
    // no RULES ancestry rule places it. Service: the image verification
    // service is its only caller.
    'VerifySlots' => 'Service',
    // The locks that keep a scheduled and a requested copy of one sync item
    // apart (#3848): like VerifySlots, static, and it extends FOGBase only for
    // the database handle. Service: the sync replicator is its only caller.
    'SyncItemLock' => 'Service',
    // The replicator's side of an HTTPS image pull (#2497), and the master's
    // write of its own TLS pin. Static, no parent, so no RULES ancestry rule
    // places them. Service: the replicator is their only caller.
    'ImagePull' => 'Service',
    'MasterPin' => 'Service',
    // The pull's two sources, their interface, and the remote pull pass
    // (ADR 0055, slice 3b). No parent, so no RULES ancestry rule places them.
    // Service: the replicator is their only caller.
    'ImagePullSource' => 'Service',
    'ImagePullNodeSource' => 'Service',
    'ImagePullRemoteSource' => 'Service',
    // The receive budget belongs to the image-pull service that shares it
    // across a peer's requests.
    'ImagePullRateLimit' => 'Service',
    'RemoteApply' => 'Service',
    'RemoteApplySchedule' => 'Service',
    'RemoteHostAssignments' => 'Service',
    'RemoteHostPrinterApply' => 'Service',
    'RemoteHostSnapinApply' => 'Service',
    'RemoteImagePick' => 'Service',
    'RemotePull' => 'Service',
    'RemoteSnapinPick' => 'Service',
    'RemotePrinterCatalog' => 'Service',
    'RemoteSnapinSource' => 'Service',
    // Managed replica file confirmations are queued and served by ImageVerify.
    'ReplicaFileHash' => 'Service',
    // The providers read scoped joins without owning model tables.
    'ArchiveOperationSnapshot' => 'Util',
    'BackgroundOperationOverview' => 'Util',
    'BackgroundOperationProvider' => 'Util',
    'ChunkIndexOverview' => 'Util',
    'ImageArchiveOverview' => 'Util',
    'ImageReplicationOverview' => 'Util',
    'ImageRestoreOverview' => 'Util',
    'ImageVerificationOverview' => 'Util',
    'RemoteSyncOverview' => 'Util',
    // Read-only release lookup and comparison shared by the version displays.
    'UpdateInformation' => 'Util',
    // Reads what root's updater writes, for the version page (#3667).
    'UpdateStatus' => 'Util',
    // The read and request side of image integrity (#2429). Static, and it
    // extends FOGBase only for the database handle, so no RULES ancestry
    // rule places it. Util: it holds no entity and no page.
    'ImageIntegrity' => 'Util',
    // The group that holds the newest copy of an image, and the checks
    // around it (#2961). Static, and it extends FOGBase only for the
    // database handle, so no RULES ancestry rule places it. Util, beside
    // ImageIntegrity, whose capture-state set it reuses.
    'ImageSource' => 'Util',
    // The requests to copy a sync item now, and the rule that says which node
    // gets it from which (#3848). Static, and it extends FOGBase only for the
    // database handle. Util: a page, two services and the node report share it.
    'SyncNow' => 'Util',
    // The images whose newest copy waits for a storage node (#4190). It has no
    // model, so it extends FOGBase and no RULES ancestry rule places it.
    // Managers, beside ImageVerificationManager, which it works like.
    'ImageCopyWaitManager' => 'Managers',
    'StoragePaths' => 'Util',
    // The state of the storage folders of a node (#3995), beside StoragePaths.
    'StoragePools' => 'Util',
    // The ID of an image store in its .fog-store-id (#4177), beside StoragePaths.
    'StoreId' => 'Util',
    // The records of the IDs that FOG read (#4177).
    'StorePlaces' => 'Util',
    // Who uses an image folder through another node, by that ID (#4177).
    'StoreUser' => 'Util',
    // The sessions and the answers of the nodes for that check (#4177).
    'StoreNodes' => 'Util',
    // The pass of FOGFileDeleter that gives each image store its ID (#4177).
    'StoreIdPass' => 'Util',
    // Attaches the folders of the nodes to the image store records (#4248).
    'StoreAttachments' => 'Util',
    // Proves with a live file that two nodes have one image folder (#4248).
    'StoreProof' => 'Util',
    // The rules to list and to change those records (#4248).
    'ImageStores' => 'Util',
    // One minimum of free space for all storage pools of an image store (#4248).
    'StoreMinimum' => 'Util',
    // Refuses one image store in two storage groups, at a save (#4177).
    'StoreClash' => 'Util',
    // What the storage node page shows of its image stores (#4177).
    'StoreStates' => 'Util',
    'ImagingEngine' => 'Util',           // image and task compatibility policy
    // The image deploy policy (#2429): off, warn or require verified. Static,
    // and it extends FOGBase only for the database handle and the settings,
    // so no RULES ancestry rule places it. Util for the same reason as
    // ImageIntegrity, whose rows it reads.
    'DeployPolicy' => 'Util',
    // Firmware release approval (#2457, phase 3). Static, and it extends
    // FOGBase only for the database handle and the settings, so no RULES
    // ancestry rule places it. Util, beside DeployPolicy.
    'FirmwareApproval' => 'Util',
    // Firmware minimum comparison and model-level report evaluation.
    'FirmwareCompliance' => 'Util',
    'FirmwareObservation' => 'Util',
    // The firmware update that follows a deploy (#3147). It sits beside
    // FirmwareApproval, whose setting it reads.
    'FirmwareAfterDeploy' => 'Util',
    // The firmware update window and limit (#2457, phase 3). Static, like
    // FirmwareApproval, and it extends FOGBase only for the settings and the
    // database handle. Util, beside it.
    'FirmwareHold' => 'Util',
    // Hardware models (#2651). The matcher is pure and extends nothing; the
    // assignment is static and extends FOGBase only for the database handle.
    // No RULES ancestry rule places either. Util: no entity, no page.
    // The catalog JSON helper is static and extends FOGBase only for the
    // database handle, and the two catalog pages share it (the rows and the
    // answers of a list, a write that worked and a refused write).
    'HardwareCatalogJson' => 'Util',
    'HardwareModelMatcher' => 'Util',
    'HardwareModelAssignment' => 'Util',
    // WinPE boot media (#2914). The store is static and extends nothing; the
    // transport is its SFTP boundary (an interface and its one adapter). No
    // RULES ancestry rule places any of them. Util: no entity, no page.
    'WebLogo' => 'Util',
    'WinpeStore' => 'Util',
    'WinpeTransport' => 'Util',
    'WinpeSshTransport' => 'Util',
    // The PHP upload limits (#3662). Static, extends nothing.
    'UploadLimit' => 'Util',
    // The chunk index of a storage node (#2487). It extends nothing, so no
    // RULES ancestry rule places it, and chunk-index.php requires it by its
    // installed path, src/Util/ImageChunker.php. Util: no entity, no page.
    'ImageChunker' => 'Util',
    // The image archive chunk store (#2806). It extends nothing, and
    // chunk-index.php requires it beside ImageChunker by its installed path,
    // src/Util/ImageArchiveStore.php. Util, beside ImageChunker.
    'ImageArchiveStore' => 'Util',
    // The files that a failed capture left. It extends nothing, and
    // chunk-index.php requires it by its installed path too.
    'CaptureLeftovers' => 'Util',
    // ArchiveUnicast resolves the authorized task's pinned archive source.
    'ArchiveUnicast' => 'Util',
    // The list, delete and restore of archived generations (#2807), shared by
    // the REST routes and the image page. It extends only FOGBase, which no
    // RULES ancestry rule places. Util: no entity, no page.
    'ImageGenerations' => 'Util',
    // Import of an existing WIM file (#3574): the header parser and the
    // import. All static, no page, no row.
    'WimFile' => 'Util',
    'WimImport' => 'Util',
    // Several images from one WIM file (#3571). All static, as WimImport.
    'WimEdition' => 'Util',
    // The change of the imaging engine (#3690). All static, as WimImport.
    'ImageEngineChange' => 'Util',
    // The job that deletes the files of an image and then changes its engine
    // (#3643). All static, as ImageEngineChange.
    'ImageEngineJob' => 'Util',
    // The move of a current image to another pool (#3128): the job, which is all
    // static, and its files on the node, one object for each SSH session.
    'ImageMoveJob' => 'Util',
    'ImageMoveFiles' => 'Util',
    // The readiness checks of WIM imaging (#3670). All static, a pure read.
    'WimReadiness' => 'Util',
    // The access fields of the two API token issue forms (ADR 0052). Static,
    // no parent, so no RULES ancestry rule places it. Util: both
    // UserManagement and FOGConfigurationPage draw it, and neither owns it.
    'TokenIssueForm' => 'Util',
    'VersionLabel' => 'Util',
    // The reader of a key file under FOG_PKI_DIR/secrets (boot PIN and
    // webhook keys). Static, no parent, so no RULES ancestry rule places it.
    // Util: BootPin and SecretBox both read through it, and neither owns it.
    'PkiSecret' => 'Util',
    // Reads a file only when the process's own user owns it (#2595). Static,
    // no parent, so no RULES ancestry rule can place it. Util: the settings
    // cache in Base and the certificate cache in Net both call it, and
    // neither may depend on the other.
    'OwnedFile' => 'Util',
    // The notices above every page (#3974). It extends FOGBase only for the
    // settings, the hooks and the user, so no RULES ancestry rule places it.
    // Util: it holds no entity and no page.
    'Notices' => 'Util',
    // What the Preferences dialog lists (#3975). Placed as Notices is: it
    // extends FOGBase only for the dates of the viewer.
    'SavedPrefs' => 'Util',
    // The lines of the Dashboard card "Needs attention" (#4370). Placed as
    // Notices is.
    'Attention' => 'Util',
    // What a capture stored for each partition (#4025). It extends FOGBase
    // only for the database. Util: it holds no entity and no page.
    'CaptureFacts' => 'Util',
    // An entity in everything but its parent -- it has a table, an id and a
    // manager, it just does not extend FOGController.
    'MACAddress' => 'Items',
    'PDODB' => 'Db',
    'DatabaseManager' => 'Db',
    'Mysqldump' => 'Db',
    'SchemaReconciler' => 'Db',
    'NodeReadSchema' => 'Db',
    // What the schema steps that retire a plugin share (#3688).
    'PluginRetirement' => 'Db',
    'ConstraintViolation' => 'Db',
    // They extend PDO and PDOStatement, and report to PDODB (#4158).
    'WatchedConnection' => 'Db',
    'WatchedStatement' => 'Db',
    'Route' => 'Router',
    // ADR 0066: Route split by concern. Each Route<Concern> class holds
    // code that left Route.php and extends FOGBase as Route does. Router.
    'RouteAuth' => 'Router',
    'RoutePrefixShim' => 'Router',
    'RouteProblem' => 'Router',
    'RouteRequest' => 'Router',
    'RouteResponse' => 'Router',
    'RouteFieldPolicy' => 'Router',
    'RouteQuery' => 'Router',
    'RouteListing' => 'Router',
    'RouteEntityDelete' => 'Router',
    'RouteEntityWrite' => 'Router',
    'RouteTasking' => 'Router',
    'RouteWebhooks' => 'Router',
    'RouteJoining' => 'Router',
    'RouteSystem' => 'Router',
    'RouteImages' => 'Router',
    'RouteSnapinTransfer' => 'Router',
    'RouteStoragePools' => 'Router',
    'RouteImageStores' => 'Router',
    'RoutePrinterCatalog' => 'Router',
    'RouteAgent' => 'Router',
    'RoutePreferences' => 'Router',
    'RouteImportExport' => 'Router',
    'RouteRead' => 'Router',
    // ADR 0066: the state of one API read, passed to the read core as an
    // argument. A plain object, so no ancestry rule places it. Router.
    'ReadScope' => 'Router',
    'OpenAPI' => 'Router',
    // ADR 0067: the metric list and its text format, for one REST route.
    'Metrics' => 'Router',
    // Its counts and the file that keeps them, beside the list.
    'MetricsCounts' => 'Router',
    'MetricsCache' => 'Router',
    // ADR 0067 D10: counts the API requests, and where it keeps the counters.
    'HttpMetrics' => 'Router',
    'ApcuCounterStore' => 'Router',
    // The deprecation headers and log line of ADR 0050; one REST helper.
    'Deprecation' => 'Router',
    'HTTPResponseCodes' => 'Router',
    'LongestFirstRouteParser' => 'Router',
    // ADR 0049: the REST error envelope and its code registry belong to the
    // router, beside the response helpers they extend.
    'Problem' => 'Router',
    'ProblemCode' => 'Router',
    // ADR 0050 section 9: the v1 response and request shapes, applied by
    // Route::printer() and the write paths. A pure REST helper.
    'V1Shape' => 'Router',
    // /api/v2 (ADR 0050): the mode of the request, then the handler layer.
    'ApiVersion' => 'Router',
    'V2Entity' => 'Router',
    'V2Handler' => 'Router',
    'V2LiveList' => 'Router',
    'V2Members' => 'Router',
    'V2Name' => 'Router',
    'V2OpenAPI' => 'Router',
    // The Remote FOG export is a read operation of the v2 router.
    'V2PeerExport' => 'Router',
    'V2Router' => 'Router',
    'V2Routes' => 'Router',
    'V2Scope' => 'Router',
    'V2Service' => 'Router',
    // Write safety of the REST API (phase 4): the entity tag and object lock,
    // the Idempotency-Key store and the rate limits. Each extends FOGBase for
    // the database link and the settings, which no RULES ancestry rule
    // places. Router, beside the response helpers they answer through.
    'ETag' => 'Router',
    'Idempotency' => 'Router',
    // Row 44: the pure HTTPS test of the request (RFC 6749 section 3.2) that
    // Route::__construct() runs before it reads a credential. Router.
    'HttpsOnly' => 'Router',
    'RateLimit' => 'Router',
    'Authorization' => 'Auth',
    'CSRF' => 'Auth',
    'SiteScope' => 'Auth',
    'Redaction' => 'Auth',
    // Auth, not Audit, even though its most load-bearing consumer is
    // Audit::actor(): it decides WHICH IDENTITY a request is acting under,
    // which is the same question Authorization and SiteScope answer about
    // that identity's reach. The audit is a reader of the answer, not its
    // owner. See ADR 0033.
    'Identity' => 'Auth',
    // Auth: it holds the scope list of the Bearer token a request came in
    // on, and Authorization::getPermissions() reads it to narrow the owner's
    // permissions (ADR 0052).
    'TokenScope' => 'Auth',
    // Router: the OAuth token endpoint (ADR 0054). It extends FOGBase only
    // for the database handle and the fault log, so no RULES ancestry rule
    // places it. It sits beside RateLimit, which it calls.
    'OAuthToken' => 'Router',
    // Assign, not Items: it is policy, not a row. Resolver decides WHAT A
    // HOST IS ASSIGNED out of its own associations plus what its groups
    // grant, and putting it next to the ORM models in Items would say it
    // was one of them. Same reasoning that puts SiteScope in Auth rather
    // than beside the sites row it reads. See ADR 0038 decision 8.
    'Resolver' => 'Assign',
    // The one check and audit of a certificate grant change (#4440). It is
    // policy over several association tables, not a row.
    'CertificateGrants' => 'Assign',
    // The inventory action writes an existing host software assignment.
    'InstalledSoftwareRemoval' => 'Assign',
    // Assign, beside Resolver: it shapes Resolver's per-entry detail into
    // the software grid's rows. It reads associations, it is not one.
    'SoftwareGrid' => 'Assign',
    'Audit' => 'Audit',
    'ActivityWindow' => 'Audit',
    'AuditStats' => 'Audit',
    'FleetStats' => 'Audit',
    'ImagingStats' => 'Audit',
    'InventoryStats' => 'Audit',
    'PerformanceStats' => 'Audit',
    'ReportWindow' => 'Audit',
    'SnapinStats' => 'Audit',
    'StorageStats' => 'Audit',
    'WindowedStats' => 'Audit',
    'Retention' => 'Audit',
    'Blame' => 'Audit',
    'FOGLdap' => 'Net',
    'FOGFTP' => 'Net',
    'FOGSSH' => 'Net',
    'FOGURLRequests' => 'Net',
    'Ping' => 'Net',
    'FOGRollingURL' => 'Net',
    // ADR 0067 D8: asks many nodes at once, with one deadline.
    'NodeProbe' => 'Net',
    'NetworkServices' => 'Net',
    // Hands an image file to the web server to send (#2504, ADR 0046):
    // static, no parent, so no RULES ancestry rule can place it. Net: it
    // speaks HTTP, beside FOGURLRequests.
    'ContentSender' => 'Net',
    // The per-task read token and the decisions of service/content.php (ADR
    // 0046): they serve image files over HTTPS, beside ContentSender, and
    // ContentToken extends FOGBase for its database handle, which no RULES
    // ancestry rule places. Net.
    'ContentToken' => 'Net',
    'ContentEndpoint' => 'Net',
    // Peer snapin grants are read by the HTTPS content endpoint.
    'SnapinTransfer' => 'Net',
    // The decisions of service/fosscripts.php: it serves the FOS root scripts
    // from the script store, and extends FOGBase for the fault log. Net,
    // beside ContentEndpoint.
    'FosScriptsEndpoint' => 'Net',
    // The FOS secret store (#2607): the decisions of service/fossecrets.php
    // and its task token check. Both extend FOGBase for the settings and the
    // fault log, which no RULES ancestry rule places. Net, beside
    // FosScriptsEndpoint.
    'FosSecretsEndpoint' => 'Net',
    'FosTaskToken' => 'Net',
    // The first IP that boots a task owns its FOS secrets (#2607): arm() and
    // release() beside the FosSecretsEndpoint that calls release().
    'TaskBootArm' => 'Net',
    // The per-task report token of the six FOS report endpoints (#2549): it
    // follows ContentToken and extends FOGBase for the same reason. Net,
    // beside it.
    'ReportToken' => 'Net',
    // The per-task upload token of a capture over HTTPS (#3028): modeled on
    // ReportToken, so Net, beside it.
    'UploadToken' => 'Net',
    // The retry decision of service/nodecert.php: static, no parent, so no RULES
    // ancestry rule can place it. Net, beside the other service decisions.
    'NodeCertIssuer' => 'Net',
    // The DNS Names validator and CA-constraint reader (#2313): static, no
    // parent, so no RULES ancestry rule can place it. Net, beside
    // NetworkServices, which reads its list rule.
    'NetworkNames' => 'Net',
    // The checks of the Routing and Relay page (#2313): static, no parent, so
    // no RULES ancestry rule can place it. Net, beside NetworkServices.
    'RelayDiagnostics' => 'Net',
    // The validator for the Network Settings page (#2267 phase 3): static, no
    // parent, so no RULES ancestry rule can place it. Net, beside
    // NetworkServices.
    'NetworkSettings' => 'Net',
    // Pure text-to-rows parsers for the DHCP lease files, with no parent, so
    // no RULES ancestry rule can place it. Net, beside NetworkServices.
    'LeaseParser' => 'Net',
    // The importer for leases read from an external DHCP server (forum
    // 18347): static, no parent, so no RULES ancestry rule can place it.
    // Net, beside LeaseParser, which it reuses.
    'LeaseImport' => 'Net',
    // The validator and renderer for DHCP reservations (#2267 phase 4b):
    // static, no parent, so no RULES ancestry rule can place it. Net, beside
    // NetworkSettings.
    'NetworkReservations' => 'Net',
    // The validator and renderer for local DNS records (#2267 DNS Records):
    // static, no parent, so no RULES ancestry rule can place it. Net, beside
    // NetworkReservations.
    'NetworkDnsRecords' => 'Net',
    // The validator and renderer for DHCP scopes (#2313): static, no parent,
    // so no RULES ancestry rule can place it. Net, beside NetworkReservations.
    'NetworkScopes' => 'Net',
    // The validator and renderer for VLAN interfaces (#2313): static, no
    // parent, so no RULES ancestry rule can place it. Net, beside
    // NetworkScopes.
    'NetworkVlans' => 'Net',
    // The per-network counts of the DHCP Scopes page (#2313): static, no
    // parent, so no RULES ancestry rule can place it. Net, beside
    // NetworkScopes.
    'NetworkCounts' => 'Net',
    // The cards of the Network Overview page (#2267): static, no parent, so
    // no RULES ancestry rule can place it. Net, beside NetworkCounts.
    'NetworkOverview' => 'Net',
    // The PXE Health checks (#2267): pure and static, no parent, so no RULES
    // ancestry rule can place it. Net, beside NetworkOverview.
    'PxeHealth' => 'Net',
    // The DHCP option 67 table and the ISC/dnsmasq examples of the relay page
    // (#2900): pure and static, no parent. Net, beside PxeHealth, whose
    // boot file names it shows.
    'DhcpBootOptions' => 'Net',
    // The served HTTPS certificate's end time and the rules of its notice
    // (#2590): static, no parent, so no RULES ancestry rule can place it.
    // Net, beside PxeHealth, whose threshold it shares.
    'CertExpiry' => 'Net',
    // The LVFS firmware cache (#2465): no parent, so no RULES ancestry rule
    // can place it. Net, beside FOGURLRequests, which it downloads with.
    'FirmwareCache' => 'Net',
    // Site boot files (#2892 phase 2): the boot-time selector has no parent,
    // so no RULES ancestry rule can place it. Net, beside NetworkScopes,
    // whose site nodes it picks from.
    'SiteBootFiles' => 'Net',
    // Its master probe and node mirror: AgentReleaseSync passes, beside it
    // in Service.
    'BootFileProbe' => 'Service',
    'BootFileMirror' => 'Service',
    // The archive and restore writes (#2974): the interface and its two
    // writers have no parent that a RULES ancestry rule could place. Service,
    // beside ImageVerify, which calls them.
    'ArchiveWrites' => 'Service',
    'DbArchiveWrites' => 'Service',
    'ApiArchiveWrites' => 'Service',
    'NodeRegisterClient' => 'Service',
    // The signed transport and the multicast writes of a storage node (#2988).
    'NodeReportClient' => 'Service',
    'NodeWrites' => 'Service',
    'MulticastSessionWrites' => 'Service',
    // The report key of a storage node and the endpoint that takes its
    // reports (#2974): both extend FOGBase for the database handle, which no
    // RULES ancestry rule places. Net, beside NodeCertIssuer.
    'NodeIdentity' => 'Net',
    'NodeCreds' => 'Net',
    'NodeCredsCache' => 'Service',
    'NodeRecordRules' => 'Net',
    'NodeRegisterEndpoint' => 'Net',
    'NodeReportEndpoint' => 'Net',
    'NodeReportOps' => 'Net',
    // The SSH host keys of a node (#3995), stored by NodeReportOps.
    'NodeSshHostKeys' => 'Net',
    // Compares the server that FOGSSH reaches with those keys (ADR 0070).
    'SshKnownKeys' => 'Net',
    // Reads storage folders on their node with those keys (#3995).
    'PoolReader' => 'Net',
    // The marked shares of the nodes (#3818): the store that the operation
    // and the page use, beside NodeReportOps, and the worker of FOGScheduler,
    // beside NodeReportClient. No RULES ancestry rule places either.
    'NodeShares' => 'Net',
    'NodeShareWorker' => 'Service',
    // The network profile (#2313 phase 7): pure logic, its writer interface,
    // the writer for the database and the audit row builders. None has a
    // parent that a RULES ancestry rule could place. Net, beside
    // NetworkScopes.
    'NetworkProfiles' => 'Net',
    'NetworkProfileWriter' => 'Net',
    'NetworkProfileDbWriter' => 'Net',
    'NetworkAuditRows' => 'Net',
    'BootMenuBase' => 'Boot',
    'IpxeBootMenu' => 'Boot',
    'UbootBootMenu' => 'Boot',
    // Extends \Exception, not FOGBase or FOGController -- a catchable
    // stand-in for the exit() UbootBootMenu's constructor used to call, so
    // no RULES ancestry rule can place it. Same subsystem, same file as the
    // class it exists for.
    'UbootRenderHalted' => 'Boot',
    // Extends FOGBase directly, not FOGController -- like MACAddress above,
    // an entity in everything but its parent. Boot, not Util, for the same
    // reason WakeOnLan is: it exists to get a host to the point where a
    // board's boot request can be answered, same subsystem as UbootBootMenu.
    'UbootTftpSync' => 'Boot',
    'Registration' => 'Boot',
    // Extends FOGBase directly, like Registration. Boot: it is the PXE
    // Replace Existing Host endpoint (#3049) and queues its deploy through
    // Registration::queueDeploy().
    'HostReplace' => 'Boot',
    // No parent, so no RULES ancestry rule can place it. Auth: it is the
    // per-IP login lockout that service/checkcredentials.php and
    // service/replacehost.php share (#3049).
    'LoginRateLimit' => 'Auth',
    'WakeOnLan' => 'Boot',
    // Boot, not Util, for the same reason WakeOnLan is: it is the vocabulary
    // of what iPXE reports on a boot, and its only writers are the boot menu
    // and the task-completion report. Util is for things belonging to no
    // subsystem at all.
    'SecureBootState' => 'Boot',
    // No parent at all, so no RULES ancestry rule can place it. Boot, for
    // the same reason SecureBootState is: its only callers are the two boot
    // menus, and what it produces is a kernel argument for the netboot path.
    'FosTlsPin' => 'Boot',
    // No parent, so no RULES ancestry rule can place it. Boot: it checks the
    // iPXE script the boot menu builds, and names the menu's item labels.
    'IpxeScriptCheck' => 'Boot',
    // No parent, so no RULES ancestry rule can place it. Boot: it reads the
    // form body iPXE posts, and only the boot menu and advanced.php call it.
    'IpxeForm' => 'Boot',
    // No parent, so no RULES ancestry rule can place it. Boot: it picks the
    // colors and draws the picture of the network boot menu (#4175).
    'MenuBackground' => 'Boot',
    // No parent, so no RULES ancestry rule can place it. Boot: it is the
    // fog.ini that iPXE injects into WinPE for a WIM task (#3029), built from
    // FosTlsPin::kernelWeb(), the kernel line's web= and fogpin=.
    'WinpeConfig' => 'Boot',
    // Extends FOGBase directly, for its settings and source check. Boot, beside
    // WinpeConfig: the same WinPE script reads both (#3576).
    'WinpeTaskInfo' => 'Boot',
    // Extends FOGBase directly, like MACAddress: a static store with no ORM
    // row of its own. Items, not Boot: it is the iPXE menu item's password
    // record, and the boot menu and the item page both read it.
    'PxeMenuPassword' => 'Items',
    // Extends FOGBase directly, like PxeMenuPassword: a static store over
    // deletedObjects with no ORM row of its own. Items: it keeps and restores
    // copies of deleted items, and the item page and the Route delete use it.
    'RecycleBin' => 'Items',
    // Printer-specific persistence for the shared recycle bin.
    'HostSnapshot' => 'Items',        // Recently Deleted host row policy
    'PrinterSnapshot' => 'Items',
    'RowSnapshot' => 'Items',         // Recently Deleted row capture and insertion
    'RecyclePolicy' => 'Items',       // Recently Deleted type registry and row policy
    // Extends FOGBase directly, like RecycleBin: a static store over
    // hostImagingRates with no ORM row of its own. Items: the checkout
    // writes it, and the host page and the multicast session page read it.
    'HostImagingRate' => 'Items',
    // Agent, not Boot: fog-agent is the management client, not the netboot
    // path. Both extend FOGBase directly -- Enrollment is the policy for who
    // gets a client certificate, Principal is the pure verifier that turns a
    // presented certificate back into a host -- so ancestry cannot place
    // them, and they are one subsystem the way the Boot classes are.
    'Enrollment' => 'Agent',
    'Principal' => 'Agent',
    'Token' => 'Agent',
    'State' => 'Agent',
    'Snapins' => 'Agent',
    'SoftwareSet' => 'Agent',
    // The two writers for what an agent reports about its own host
    // (design 0006). Named *Facts rather than Inventory and Software
    // because both of those already name an Items class -- these write
    // those rows, they are not those rows.
    'InventoryFacts' => 'Agent',
    'SoftwareFacts' => 'Agent',
    // The writer for what an agent reports about who is logged on (design
    // 0008). Named UserSessions rather than UserTracking because that name
    // is already an Items class for the legacy event table -- this writes
    // hostUserSession rows, it is not either of those rows.
    'DirectoryFacts' => 'Agent',
    'DirectoryPlacement' => 'Agent',
    // The join half of directory membership (design 0009 section 6): the
    // one class that decides whether a credential leaves this server.
    'DirectoryJoin' => 'Agent',
    // Target-based rejoin: task eligibility, operation planning and
    // claiming, and the durable rejoin state. Their parent chains do not
    // select an Agent bucket, so they are placed here explicitly.
    'DirectoryTask' => 'Agent',
    'DirectoryOperation' => 'Agent',
    'DirectoryRejoin' => 'Agent',
    'DirectoryPlacementIntent' => 'Agent',
    // The certificate-to-host identity check: its parent chain does not
    // select an Agent bucket, so it is placed here explicitly.
    'MachineIdentity' => 'Agent',
    'PeerApproval' => 'Agent',
    // The writer for the links a host is on, and the class that asks an
    // awake agent to broadcast a wake for a sleeping neighbor (design
    // 0011). Network and Wake would both be far too general as Items
    // names; these write hostNetwork and agentWake rows.
    'NetworkFacts' => 'Agent',
    'WakeRelay' => 'Agent',
    // The writer for what an agent reports about its installed printers
    // (design 0010). Same naming reason: Printer is already an Items
    // class for the assignable printer -- this writes hostPrinter and
    // hostSpooler rows, it is not that row.
    'PrinterFacts' => 'Agent',
    'PrinterSet' => 'Agent',
    // The certificate list and result writer (#4440, ADR 0073).
    'CertificateSet' => 'Agent',
    // The second writer for hosts.hostSbState (design 0012). Named
    // SecureBootFacts and not SecureBootState because THAT name is the Boot
    // class holding the six state names -- this reports observations into
    // that vocabulary, it does not define it.
    'SecureBootFacts' => 'Agent',
    'UserSessions' => 'Agent',
    // The version an agent should be running (design 0015). Extends FOGBase
    // directly, like Enrollment and State, so ancestry cannot place it.
    // Agent and not Util because it is only ever read through the agent's
    // desired state -- and not Items, because it is not a row: it reads a
    // host column and a global setting and decides which of the two wins.
    'Update' => 'Agent',
    // The server's copy of fog-agent releases (design 0015): the signed
    // manifest, the files hosts need, and which versions to keep. Agent for
    // the same reason as Update, which it serves; FOGAgentReleaseSync only
    // calls its sync().
    'Releases' => 'Agent',
    // The host rename an agent's poll may ask for (FOG_AGENT_NAME_FROM_CLIENT).
    // Extends FOGBase directly, like Enrollment, so ancestry cannot place it.
    // Agent because only the agent poll calls it.
    'ReportedName' => 'Agent',
    // The agent seats of a host, one per OS (fog-agent design 0019): which
    // key a client certificate binds to, and which seat owns the directory.
    // Extends FOGBase directly, like Enrollment, so ancestry cannot place it.
    'Seat' => 'Agent',
    // The server's cache of WinGet installers (fogproject#2236): which
    // installers to keep, and the manifest each agent gets. Agent for the
    // same reason as Releases; FOGAgentReleaseSync only calls its sync().
    'SoftwareCache' => 'Agent',
    'TaskingElement' => 'TaskHandling',
    'TaskQueue' => 'TaskHandling',
    'TaskError' => 'TaskHandling',
    // Admission conflicts and confirmation of native task cancellation.
    'TaskConflicts' => 'TaskHandling',
    // The boot token of a hostless task (forum 18086, ADR 0044): issues the
    // task from the boot menu and finds it again from every FOS endpoint.
    // Task machinery, beside TaskingElement, which calls it first.
    'BootToken' => 'TaskHandling',
    // Admission and task-bound reporting for read-only firmware maintenance.
    'MaintenanceInventory' => 'TaskHandling',
    // Checks and stores the progress FOS posts to /fos/v1/task/progress.
    // Task machinery: it writes the task's progress columns.
    'FosProgress' => 'TaskHandling',
    // Checks and stores the screen FOS posts to /fos/v1/task/screen.
    'FosScreen' => 'TaskHandling',
    'Timer' => 'Util',
    'FOGCron' => 'Util',
    'FOGLogPaths' => 'Util',
    // Util because it belongs to no subsystem: it answers "do these hosts
    // agree about this column", which the group page and any mass edit over
    // a selection both need and neither owns. Not Items -- it is not a row.
    'SharedHostValues' => 'Util',
    // Core allowlist and value rules shared by the peer API and management page.
    'SharedSettings' => 'Util',
    // Util for the same reason: reducing a submission to leave/set/clear
    // belongs to whichever form is doing the editing, and to none of them.
    'MassEdit' => 'Util',
    // Util for the same reason: the boot menu, the iPXE pages and
    // PXEMenuOptions::save() all use the one menu-order rule, and none owns it.
    'PxeMenuOrder' => 'Util',
    // Util beside PxeMenuOrder: it plans an iPXE menu import from plain rows
    // and a snapshot, with no database, so the plan is testable on its own.
    // Not Items -- it is not a row; not Pages -- it renders nothing (#2272).
    'IpxeImport' => 'Util',
    // Util for the same reason: the image task report and the FOG Settings
    // test email both send through it, and neither page owns it.
    'Mailer' => 'Util',
    // Util for the same reason: the FOG Settings page, Setting::save() and
    // service/hostinfo.php all use it, and none of them owns it (#2193).
    'DebugSshKeys' => 'Util',
    // Util for the same reason: UserManagement, FOGConfigurationPage, Route,
    // Setting::save() and the import all check passwords through it, and
    // none of them owns it (#2514).
    'PasswordPolicy' => 'Util',
    // Util for the same reason: the post-download editor page and its tests
    // use them, and none owns them (#2322). StorageScripts reads and writes
    // the scripts on the source node over SFTP; ShellScriptCheck runs bash -n.
    'StorageScripts' => 'Util',
    'ShellScriptCheck' => 'Util',
    // Util for the same reason: the script store, its import, the listing
    // rules and the editor all use them, and none owns them. No parent, so
    // no RULES ancestry rule can place them.
    'FosScriptStore' => 'Util',
    'FosScriptImport' => 'Util',
    'ScriptTree' => 'Util',
    // Util for the same reason: the sync replicator (FOGService) uses it now,
    // and the Storage Sync page and SyncPath::save() will. None owns it
    // (#2336).
    'SyncPathRules' => 'Util',
    // Util for the same reason: every service, service_lib.php, FOGBase's own
    // logs, the Log Viewer and Setting::save() use it (#3924).
    'ServiceLog' => 'Util',
    'StorageScriptConflict' => 'Exception',
    // A storage node does not say which image store it has (#4177). It
    // extends a PHP class, so no RULES ancestry rule places it.
    'StoreUnread' => 'Exception',
    // The refusal of a group multicast deploy that spans storage groups
    // (#2313). No class it extends is placed by RULES.
    'MulticastSplitRequired' => 'Exception',
    // The question a group multicast deploy asks when some hosts are much
    // slower than the rest (#2391). The same home as its sibling above.
    'MulticastSpeedSplitSuggested' => 'Exception',
    // The refusal DeployPolicy throws (#2429). No class it extends is placed
    // by RULES.
    'DeployRefused' => 'Exception',
    // ArchivePreparing has its own boot retry response.
    'ArchivePreparing' => 'Exception',
    // The refusal of a capture of a protected image. No class it extends is
    // placed by RULES.
    'ImageProtected' => 'Exception',
    // The tie of several hosts for the MAC addresses of a computer. No class it
    // extends is placed by RULES.
    'MacTie' => 'Exception',
    'SnapinSaveException' => 'Exception',
    'SnapinFileProtected' => 'Exception',
    'UploadException' => 'Exception',
    // The 409 an edit POST answers when two writers changed one column
    // (#2693). It extends \Exception, which RULES does not place.
    'EditConflict' => 'Exception',
    // The 409 a create answers when it hits a unique key (#2756). It extends
    // \Exception, which RULES does not place.
    'DuplicateKey' => 'Exception',
    // The 500 a page post answers when a write fails below its build
    // closure (#2791). It extends \Exception, which RULES does not place.
    'ServerFault' => 'Exception',
    // The 403 assertPermission() and assertTaskType() throw when a token's
    // scope list caused the refusal; it carries the scope for the
    // insufficient_scope header (scorecard row 75). Auth, beside the
    // Authorization class that throws it; it extends \Exception, which RULES
    // does not place.
    'ScopeMissException' => 'Auth',
    // The key and the cipher for a remote server's API token (ADR 0055, slice
    // 3b). Static, no parent, so no RULES ancestry rule places it. Util: it
    // reads through PkiSecret as SecretBox does, and no entity owns it.
    'PeerExportOrigin' => 'Util',
    'RemoteSecret' => 'Util',
    // Seals the stored credentials in the database under secrets/stored.key
    // (#3156). Static, no parent, so no RULES ancestry rule places it. Util:
    // it reads through PkiSecret, and every entity and page that holds a
    // credential calls it.
    'StoredSecret' => 'Util',
    // Outbound webhooks (ADR 0051 section 6). Both are static. The outbox
    // extends FOGBase only for the database handle and the fault log, and
    // the box extends nothing (it calls FOGBase::aesencrypt()), so no RULES
    // ancestry rule places either. Their own bucket, Webhook, because the
    // sender's classes join them.
    'Outbox' => 'Webhook',
    'SecretBox' => 'Webhook',
    // The sender's classes (ADR 0051 section 6): the endpoint URL guard, the
    // signature, the retry schedule, the HTTP send and the owner filter.
    // All static and none extends anything, so no ancestry rule places them.
    'UrlGuard' => 'Webhook',
    'Signer' => 'Webhook',
    'RetrySchedule' => 'Webhook',
    'Transport' => 'Webhook',
    'Matcher' => 'Webhook',
    // The endpoint service the REST routes and the Webhooks page share
    // (ADR 0051 section 6), and the refusal it throws. Endpoints extends
    // FOGBase for the database handle and the clock; WebhookProblem extends
    // \Exception, which RULES does not place.
    'Endpoints' => 'Webhook',
    // The host, image and snapin events (#3216). Static, extends FOGBase for
    // the database handle and the fault log, like Outbox.
    'EntityEvents' => 'Webhook',
    // The body of a delivery by API version (ADR 0051). Static, no parent.
    'EventBody' => 'Webhook',
    'WebhookProblem' => 'Exception',
];

/**
 * Bucket by ancestry, most specific first.
 *
 * Order matters: a manager's chain reaches FOGController through
 * FOGManagerController on some models, so Managers has to be asked first.
 */
const RULES = [
    'FOGManagerController' => 'Managers',
    'FOGController' => 'Items',
    'FOGService' => 'Service',
    'FOGClient' => 'Client',
    // The four discovery kinds. Ancestry rather than 52 TABLE rows because
    // the parent IS the definition of the kind -- a class extending FOGPage
    // is a page, and there is no way to write one that belongs elsewhere.
    // ReportManagement before FOGPage: a report extends ReportManagement,
    // which extends FOGPage, so the more specific ancestor has to be asked
    // first or every report buckets as a page.
    'ReportManagement' => 'Reports',
    'FOGPage' => 'Pages',
    'Hook' => 'Hooks',
    'Event' => 'Events',
];

const SRC = 'packages/web/src/';

$mode = $argv[1] ?? '';
if (!in_array($mode, ['--check', '--manifest', '--buckets'], true)) {
    fwrite(STDERR, "usage: {$argv[0]} --check|--manifest|--buckets\n");
    exit(2);
}

$root = dirname(__DIR__);
chdir($root);

$files = array_filter(
    array_map('trim', explode("\n", (string) shell_exec('git ls-files "packages/web/*"'))),
    function ($f) {
        if ('' === $f || in_array($f, EXCLUDE, true)) {
            return false;
        }
        if (0 === strpos($f, 'packages/web/vendor/')) {
            return false;
        }
        // The movable population: legacy class files, plus anything already
        // under src/. Discovery-named files are excluded by not matching.
        return (bool) preg_match('#^packages/web/lib/.+\.class\.php$#', $f)
            || (0 === strpos($f, SRC) && '.php' === substr($f, -4));
    }
);

$errors = [];
$declared = [];   // name => ['file' => path, 'parent' => ?string]

foreach ($files as $file) {
    $types = declaredIn($file);
    if (1 !== count($types)) {
        $errors[] = sprintf(
            '%s declares %d types (%s); PSR-4 addresses one class per file',
            $file,
            count($types),
            0 === count($types) ? 'none' : implode(', ', array_column($types, 'name'))
        );
        continue;
    }
    $name = $types[0]['name'];
    // Checked HERE and not against the target below, because $declared is
    // keyed by name: a second file declaring an existing name would simply
    // overwrite the first, the scan would report one fewer class than the
    // tree holds, and every downstream collision check would have nothing
    // left to see. Found by mutation -- renaming Timer to Ping left --check
    // green and moved the total from 202 to 201.
    if (isset($declared[$name])) {
        $errors[] = sprintf(
            'two files declare "%s": %s and %s. PHP resolves whichever loads '
            . 'first; under the multi-root map that is decided by root order.',
            $name,
            $declared[$name]['file'],
            $file
        );
        continue;
    }
    $declared[$name] = ['file' => $file, 'parent' => $types[0]['parent']];
}

$buckets = [];
$manifest = [];
$deferred = [];
$targets = [];
$basenames = [];

foreach ($declared as $name => $info) {
    $bucket = bucketOf($name, $declared);
    if (null === $bucket) {
        $errors[] = sprintf(
            '%s (%s) matches no rule in RULES and is absent from TABLE. '
            . 'Add it to TABLE in %s -- a class with no chosen home lands in '
            . 'one nobody picked.',
            $name,
            $info['file'],
            basename(__FILE__)
        );
        continue;
    }
    $buckets[$bucket][] = $name;
    $target = SRC . $bucket . '/' . $name . '.php';

    $key = strtolower($target);
    if (isset($targets[$key])) {
        $errors[] = sprintf(
            'target collision (case-insensitively): %s and %s both want %s',
            $info['file'],
            $declared[$targets[$key]]['file'],
            $target
        );
        continue;
    }
    $targets[$key] = $name;

    // Names differing only in case: distinct to PHP's declaration table but
    // one file on a case-insensitive filesystem, and one key in the reverse
    // bridge's lowercase map. Identical names are caught earlier, when
    // $declared is built.
    $bkey = strtolower($name);
    if (isset($basenames[$bkey])) {
        $errors[] = sprintf(
            'two classes fold to the basename "%s": %s (%s) and %s (%s). '
            . 'The reverse bridge keys its map on the lowercased name and '
            . 'would have two answers for one key.',
            $bkey,
            $name,
            $info['file'],
            $basenames[$bkey],
            $declared[$basenames[$bkey]]['file']
        );
        continue;
    }
    $basenames[$bkey] = $name;

    if (isset(DEFERRED[$name])) {
        $deferred[$name] = $info['file'];
        continue;
    }
    if ($info['file'] !== $target) {
        $manifest[$info['file']] = $target;
    }
}

if ('--buckets' === $mode) {
    ksort($buckets);
    $total = 0;
    foreach ($buckets as $bucket => $names) {
        sort($names);
        printf("%-13s %3d\n", $bucket, count($names));
        $total += count($names);
    }
    printf("%-13s %3d\n", 'TOTAL', $total);
    exit(count($errors) > 0 ? 1 : 0);
}

if ('--manifest' === $mode) {
    ksort($manifest);
    foreach ($manifest as $from => $to) {
        printf("%s\t%s\n", $from, $to);
    }
    exit(count($errors) > 0 ? 1 : 0);
}

if (count($errors) > 0) {
    fwrite(STDERR, count($errors) . " problem(s):\n");
    foreach ($errors as $e) {
        fwrite(STDERR, "  $e\n");
    }
    exit(1);
}

$done = count($declared) - count($manifest) - count($deferred);
printf(
    "ok: %d class(es), %d bucket(s); %d already in place, %d to move",
    count($declared),
    count($buckets),
    $done,
    count($manifest)
);
if (count($deferred) > 0) {
    printf(", %d deferred (%s)", count($deferred), implode(', ', array_keys($deferred)));
}
printf("\n");
exit(0);

/**
 * The bucket a class belongs to, or null if nothing places it.
 *
 * Walks the ancestry inside the scanned set; a parent outside it (\Exception,
 * a Composer package) simply ends the walk. The hand-filed table is consulted
 * FIRST so an explicit decision always beats a derived one -- MACAddress is
 * the worked example, filed into Items despite deriving nowhere.
 *
 * @param string $name     the class to place
 * @param array  $declared name => ['file' => string, 'parent' => ?string]
 *
 * @return string|null
 */
function bucketOf($name, array $declared)
{
    if (isset(TABLE[$name])) {
        return TABLE[$name];
    }
    $seen = [];
    $cursor = $name;
    while (isset($declared[$cursor]['parent'])
        && null !== $declared[$cursor]['parent']
        && !isset($seen[$cursor])
    ) {
        $seen[$cursor] = true;
        $cursor = $declared[$cursor]['parent'];
        foreach (RULES as $ancestor => $bucket) {
            if ($cursor === $ancestor) {
                return $bucket;
            }
        }
        if (!isset($declared[$cursor])) {
            break;
        }
    }
    return null;
}

/**
 * The types a file declares, with each one's parent.
 *
 * Token-based rather than regex: `Foo::class` puts T_CLASS in the stream
 * after a T_DOUBLE_COLON, and an anonymous class puts one before a `(`.
 * Both are skipped. The parent is read from the T_EXTENDS that follows,
 * unqualified -- every FOG class extends a FOG class by short name.
 *
 * @param string $file path to read
 *
 * @return array[] each ['name' => string, 'parent' => ?string]
 */
function declaredIn($file)
{
    $tokens = token_get_all((string) file_get_contents($file));
    $count = count($tokens);
    $out = [];

    for ($i = 0; $i < $count; $i++) {
        if (!is_array($tokens[$i])
            || !in_array($tokens[$i][0], [T_CLASS, T_INTERFACE, T_TRAIT], true)
        ) {
            continue;
        }
        $back = $i;
        while (--$back >= 0
            && is_array($tokens[$back])
            && T_WHITESPACE === $tokens[$back][0]
        ) {
            continue;
        }
        if (isset($tokens[$back])
            && is_array($tokens[$back])
            && T_DOUBLE_COLON === $tokens[$back][0]
        ) {
            continue;
        }
        $j = nextSignificant($tokens, $i, $count);
        if (null === $j || T_STRING !== $tokens[$j][0]) {
            continue;
        }
        $name = $tokens[$j][1];
        $parent = null;
        $k = nextSignificant($tokens, $j, $count);
        if (null !== $k && T_EXTENDS === $tokens[$k][0]) {
            $p = nextSignificant($tokens, $k, $count);
            if (null !== $p && T_STRING === $tokens[$p][0]) {
                $parent = $tokens[$p][1];
            }
        }
        $out[] = ['name' => $name, 'parent' => $parent];
    }
    return $out;
}

/**
 * Index of the next array token that is neither whitespace nor a comment.
 *
 * @param array $tokens the token stream
 * @param int   $from   index to search after
 * @param int   $count  total tokens
 *
 * @return int|null
 */
function nextSignificant(array $tokens, $from, $count)
{
    for ($j = $from + 1; $j < $count; $j++) {
        if (!is_array($tokens[$j])) {
            return null;
        }
        if (in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }
        return $j;
    }
    return null;
}
