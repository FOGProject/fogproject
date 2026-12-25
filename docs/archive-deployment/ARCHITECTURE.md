# Deployment of archived image generations

Approved design for [FOGProject/fogproject#3129](https://github.com/FOGProject/fogproject/issues/3129). Source baseline [`81d1645dbe8367adbe1507921ddb3eb1a08b5e89`](https://github.com/FOGProject/fogproject/commit/81d1645dbe8367adbe1507921ddb3eb1a08b5e89) on `working-1.9`.

## Agreed scope

Current stays the default. Web Deploy and Multicast gain an explicit archived-generation choice. The two existing PXE deploy entries gain the choice behind a setting that defaults to off. Web scheduling retains its existing permissions. PXE Deploy Image retains its menu login policy, and Deploy Image using PIN retains the image PIN. The generation choice grants no access by itself.

The serving node rebuilds and verifies the entire selected generation before FOS can start imaging. One temporary tree belongs to each unicast task or native multicast session. Archived deployment leaves the current image intact and creates no image record. Native FOS receives its usual files and metadata through the existing NFS, HTTPS and multicast contracts. The first release uses reconstruction for every path. [Accepted scope](https://github.com/FOGProject/fogproject/issues/3129#issuecomment-7868760255) · [Reconstruction and authorization](https://github.com/FOGProject/fogproject/issues/3129#issuecomment-7872212307) · [Integrity before imaging](https://github.com/FOGProject/fogproject/issues/3129#issuecomment-7873074704)

## Source audit

| Area | Reuse and gap on the baseline |
|---|---|
| Archive catalog | `ImageGenerations::listFor()` and `ImageArchiveManager` supply archived state, capture details and catalog operations. `requestRestore()` creates a destination record using source image settings. Archived deploy needs a generation-specific settings snapshot and skips the Restore destination lifecycle. |
| Restore and chunk store | `ImageVerify::_restoreStart()` prepares native rebuild jobs and `_restoreExpected()` resolves expected files. `packages/service/lib/chunk-index.php` runs `ImageArchiveStore::restore()`. Its private `_rebuild()` checks the recipe file set, estimates required space, reads and verifies chunks, and checks rebuilt file hashes and known sizes. Factor out the verified rebuild into a shared operation with a controlled destination. Preserve Restore's manifest/ingest fallback for Restore itself. Archived deployment requires the generation manifest. |
| Node ownership | `ImageVerify`, `ArchiveWrites`, its DB/API implementations and the archive owner marker provide node execution and reporting precedents. Resolve the archive against the selected serving node's proven local storage and manifest. A shadow database or another node's copy cannot establish local readiness. |
| Task lifecycle | `TaskQueue`, `TaskingElement`, `TaskError` and `service/hostinfo.php` are existing lifecycle boundaries. `TaskLog` already backs imaging history. Audit scheduling, boot, check-in, completion, cancellation and deletion callers together before changing task state. |
| NFS | The existing boot and check-in flows hand the export and image path to FOS. Keep the configured root and mount contract. Supply a server-owned relative path for a Ready source at every delivery step. |
| HTTPS | `ContentToken`, `ContentEndpoint` and `ContentSender` already authorize and serve task content. Resolve the verified source at the authenticated task lookup and keep existing token scope, confinement and send semantics. Replication endpoints retain their existing source rules. |
| Multicast | `MulticastSessionWrites`, `MulticastTask` and `MulticastManager` own session scheduling, sender files and membership lifecycle. Session assignment, client boot metadata, sender selection and cleanup need the same generation binding. |
| PXE | `IpxeBootMenu`, `BootMenuBase`, `Registration::queueDeploy()` and the existing PIN flow are the integration points to trace. Preserve each current entry's authorization, including the final submission. |

No related implementation PR was found in the GitHub searches for #3129 and archived-generation deployment. The baseline search found no dedicated archived deployment resolver. [Contribution guide](https://github.com/FOGProject/fogproject/blob/81d1645dbe8367adbe1507921ddb3eb1a08b5e89/CONTRIBUTING.md) · [Repository development rules](https://github.com/FOGProject/fogproject/blob/81d1645dbe8367adbe1507921ddb3eb1a08b5e89/CLAUDE.md)

## Approved design

The maintainer approved the six implementation slices and closed the architecture questions. This draft records the decisions and tracks the implementation PRs. Current remains the default in every entry point. FOS continues to use its existing image-file and argument interfaces. Chunk streaming and HTTP Range support are outside this work. [Review](https://github.com/FOGProject/fogproject/pull/3187#issuecomment-7929889420) · [Final decisions](https://github.com/FOGProject/fogproject/pull/3187#issuecomment-7929960106)

### Generation metadata and source

Snapshot the image type, partition mode, file format, compression, operating system and imaging engine with the generation's capture settings. When a capture replaces a generation, retain the previous generation's recorded settings with its archive row. The chooser also offers legacy archives and labels them **settings not recorded**. Those deploy with the image's current settings. Continue applying existing engine eligibility and authorization rules.

A failed snapshot read keeps the archive with NULL settings and logs one fault with the image, generation and error. The successful capture keeps its existing audit outcome. The settings store JSON null for an unset compression, format or OS, and the real integer otherwise. Format `0` (Partclone Gzip) and compression `-1` (use the global level) are real values and pass through unchanged. Delivery applies the native rule: it uses the compression only when it is numeric and greater than `-1`, else `FOG_PIGZ_COMP`.

One internal source belongs to a unicast task or an effective multicast session. It pins the image, generation, archive and serving node, approved root and selected settings. Creation must reject a missing or ineligible archive. Resolve the archive root on the actual serving node with `StoragePaths::resolve($image, $node)`. Persist the resolved root and compare a fresh resolution at boot, check-in, HTTPS content lookup and multicast sender start. A resolver exception or changed root refuses delivery. Site multicast binds to the node that actually sends and requires its archive row at creation. Native join admission stays in force. A resumed session reuses the tree only while its source is Ready.

### Preparation and cleanup

- Extend the existing Restore hold in `ImageArchiveManager::markTrimmed()`, `markDeleting()` and `keepList()` with the open deployment source. Acquisition and deletion must serialize on the same archive row. The sweep recomputes its keep list each pass.
- Acquire the archive-row lock before reading or locking source rows and before acquiring any other lock that the delete paths take after the archive. Whole-image and serving-node deletion refuse with HTTP 409 naming the task or multicast session while its source is Preparing or Ready. The operator can cancel the owner and retry. Recently Deleted restores archive rows without reviving deployment sources.
- Reconciliation moves sources whose task or multicast session is missing or terminal into a terminal state to release their holds. An authoritative lookup that successfully returns no source after image or node deletion refuses delivery and permits cleanup of a tree owned by that missing source. A failed lookup refuses delivery and leaves the tree for a later successful reconciliation pass.
- `FOGImageVerify` owns the work through `chunk-index.php` and the existing archive reporting machinery. A queued deploy-prepare takes priority over new ingest and sweep jobs. A running child finishes or is canceled before another starts. One child per node and `_checkRoom()` cover space admission. An unreadable space measurement or failed write refuses the prepare and discards partial output.
- Build in a private staging directory on the resolved filesystem and atomically rename to `<root>/.chunks/fog-<ID>/deploy/<source id>`. The sibling `restore/` namespace is reserved for Restore. The server derives all paths. The complete file set and every per-file SHA-256 must match the generation manifest before Ready. That verification satisfies `IMAGEVERIFYDEPLOYPOLICY` for the archive. The current copy's verification state has no effect on the archived decision.
- PXE displays **Preparing generation N** with a timed retry while the task is preparing. `hostinfo.php` refuses a source other than Ready. Boot, check-in, content and sender handoffs verify Ready and the current resolved root before serving. HTTPS uses the existing per-task read token and content endpoint with the bound source. Replication keeps its current rules.
- Remote workers report ready or failed through `NodeReportEndpoint` using its existing signed node reports and `restoreMove` node-membership rule. The endpoint delegates to `NodeIdentity::authenticate()`. Content replication keeps its existing HMAC rules. Accept only allowed transitions for the bound source. Stale reports must leave a canceled or terminal source terminal.
- When a source leaves Preparing, the worker signals its running child with SIGTERM and follows the abort cleanup path. Terminal task states and multicast session end drive teardown. Sweep removes leftover owned deploy trees whose source is terminal or gone. Holds use the existing lifecycle and SQL guards. The design has no heartbeat lease or reservation ledger.

### API and schema

Follow ADR 0066. `RouteTasking` owns API task start and cancel. `RouteImages` owns generation operations and PIN management. Exercise whole-image deletion through `RouteEntityDelete`. Preserve the existing `Route::` forwarders, dispatch, scope and field policy. Any new task field belongs to API v1 and its OpenAPI contract. Web forms, PXE, FOS check-in, HTTPS and multicast continue through their native entry points. [ADR 0066](https://github.com/FOGProject/fogproject/blob/1491687c5c15b48df09556bf5750f56005462fad/docs/adr/0066-the-api-router-is-split-into-classes-by-concern.md)

Add one guarded migration per `packages/web/commons/schema-named/gh3129-<slug>.php`. Match the immutable step ID and filename, put the ID on its own line, and declare actual dependencies. Qualify new steps with the file and self-guard tests, regeneration of the schema manifest where required and the applicable CI schema legs. [Schema format](https://github.com/FOGProject/fogproject/pull/3195)

Any FOS build that can deploy Current over the same transport qualifies for the corresponding run. Record the exact build. PR F records the deployed generation in history and audit, with Current distinguishable and historical entries surviving archive pruning.

See the [implementation plan](IMPLEMENTATION-PLAN.md), [task tracker](TASKS.md), [test plan](TEST-PLAN.md) and [validation record](VALIDATION.md).
