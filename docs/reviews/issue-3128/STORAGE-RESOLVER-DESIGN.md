# Shared storage path resolver

FOG issue #3128 · Approved design · Server baseline `24c5c3fa528cd165699625e56814b12d57f568af` on `working-1.9`.

[Consumer audit](STORAGE-PATH-CONSUMERS.md) · [Regression test plan](STORAGE-RESOLVER-TEST-PLAN.md) · [Final maintainer decision](https://github.com/FOGProject/fogproject/pull/3265#issuecomment-7925320554)

## Placement and resolution

Each storage node can have multiple paths and one default. Placement is per image per node. The image's relative folder and logical identity remain shared. Replication resolves both ends independently so each receiver uses its own assignment. Every path has a `dev` directory on the same filesystem as its live image tree. [Maintainer decision](https://github.com/FOGProject/fogproject/issues/3128#issuecomment-7869556246)

The caller authorizes the operation and chooses the storage node through the existing FOG flow. The sole image path resolver takes an image and the chosen node and returns the storage path or throws. It reads the image-on-node assignment and node path record. An absent assignment uses the node default. An explicit assignment must resolve to its own usable path. Errors identify the configured path or missing assignment and the reason. Selection of another pool is never a recovery action. Automatic placement runs only at image creation or during an explicit move.

The caller pairs the returned root with its existing relative image folder and transport rules. Existing native checks remain at their current boundaries, including capture destination checks, deployment and verification policy, and transport authorization. The resolver does not pick or authorize nodes, make remote eligibility calls, or change task authorization. Image-less callers such as exports and node-wide listings use approved node path records. Snapins and FOS scripts retain their separate roots.

## Model, upgrade and first-version scope

| Record | Purpose |
| --- | --- |
| Node path | Node, absolute path, default flag, enabled status, minimum free space, and one recorded filesystem UUID when available. Scope the path to its owning node. Validate paths and reject symlinks and nested pools. |
| Image on node | Unique (image, node), with a path belonging to that same node and a moving state used by the move workflow. No row means the current default. |

Add one self-guarding named step in `packages/web/commons/schema-named/gh3128-storage-paths.php`. The ID matches the filename, existing schema files stay frozen, and the normal named-step ledger and loader apply. Preserve the existing default configuration and image bytes. The step records the main server's default and the UUID of the filesystem mounted at that path. Each other node's installer records the filesystem UUID of its own default during the existing registration or update through `maintenance/create_update_node.php`. The schema step does not contact remote nodes. An offline node's existing default continues under today's rules until the installer records its identity. No administrator confirmation or separate enrollment state is required. [ADR 0064](https://github.com/FOGProject/fogproject/blob/24c5c3fa528cd165699625e56814b12d57f568af/docs/adr/0064-a-schema-step-after-570-is-named-and-the-database-records-each-id.md) · [Per-file schema change #3195](https://github.com/FOGProject/fogproject/pull/3195)

### Existing installations

An upgrade keeps the existing default immediately usable without administrative action. Preserve the current NFS path, the FTP/SFTP alias when `ftppath` and `path` differ, and existing capture configuration. Status or export discovery introduced for new paths must not gate a working pre-existing export arrangement. Existing protections and actual transport errors still apply. The schema backfill creates no per-image assignment, never rewrites exports or bytes, and never requires a marker file.

A remote node that is offline during upgrade still has its existing default recorded by configuration. When it returns before its installer update, it uses the legacy behavior. At its own installer update it records the identity of its default through existing registration. Once a native path has a filesystem UUID, refuse writes when the mounted filesystem UUID differs or cannot be read. An unattested legacy default keeps its existing behavior until the existing installer flow records its UUID. An intentional `/images` on the system filesystem remains supported because the comparison is with the recorded value for the path.

Changing a native node default must be transactional. Lock the node record, write an explicit assignment to the old pool for every image on that node that depended on the old default, and switch the default in the same transaction. Preserve existing explicit assignments. No image bytes move. Exclude images outside that node’s existing copy scope. Update Capone and its bundled plugin pin in the same release. The conversion must preserve each consumer's single-path result, including distinct transport aliases. Keep node CRUD and the installer compatible with existing configured fields.

## Exports and transport

The installer or a root-side command manages one NFS export pair for each path. The image root serves reads and the same-filesystem `dev` permits capture writes according to existing export permissions. The UI displays export state and never edits exports. Every newly managed path requires its export pair before writes, including HTTPS writes. The upgrade retains working existing exports and does not impose a new status-inspection prerequisite on the legacy default. The installer also writes one web-server send entry per path. Preserve the current `FOG_SEND_ROOT` confinement and select the installed entry for the resolved path. Provisioning preserves unrelated administrator exports and the legacy default mapping. The NFS generator must account for unique export IDs and existing NFSv3 and NFSv4 clients when adding pairs. [Maintainer export decision](https://github.com/FOGProject/fogproject/pull/3265#issuecomment-7925183984) · [exports(5)](https://man7.org/linux/man-pages/man5/exports.5.html)

Retain FOS's local mountpoint and image-relative folder. Derive boot, check-in, capture, multicast and HTTPS paths from the same placement. Keep the existing transport confinement and [#3126 capture guard](https://github.com/FOGProject/fogproject/pull/3152). Existing serving code remains responsible for authorization and for ensuring that the requested file belongs to the resolved root and manifest. Continue to scope status and cleanup to the appropriate storage paths.

## Move and archived generations

Use existing task records to detect whether capture, deploy or replication uses the image on the node. Refuse a move while any such task is using the copy. While a move is running, the image-on-node row's moving state refuses new work for that image and node with a being-moved error. Check and change that state together with the existing task admission check so simultaneous operations cannot both start. This is the first-version concurrency contract.

Copy both the current image and archived generations to the selected destination, verify them, switch the assignment, then remove the old copy. Report progress and log the result. A failure before switching leaves the source authoritative. A cleanup failure after switching leaves the destination authoritative and the old copy available for safe cleanup. Preserve generation metadata, manifests and indexes, and make cleanup respect shared archive references.

For [#3187](https://github.com/FOGProject/fogproject/pull/3187), Current remains the default. An explicit archived deployment reconstructs and verifies the entire generation on the serving node before imaging. One temporary tree belongs to a unicast task or a multicast session. The ordinary deploy task itself keeps the image on the node in use until it ends, and the move checks that task. No separate placement revision or hold record is required. Use the existing archive cleanup rules and keep the reconstructed tree out of the current image. [Archived-generation reconstruction decision](https://github.com/FOGProject/fogproject/issues/3129#issuecomment-7873074704) · [Review decision](https://github.com/FOGProject/fogproject/pull/3265#issuecomment-7925183984)

## Remote sizing and separate snapin storage

The merged [#3261](https://github.com/FOGProject/fogproject/pull/3261) uses SFTP to size images on remote native and external masters. Switch its `ImageSize::remoteImagePath()` seam to the shared resolver for the image and remote master. Keep the scanner's successful-size and failure behavior. A failed login, listing or stat keeps the last known size. The external image list uses approved image roots through the node-wide listing path. External snapin lists and [#3259 snapin hashing](https://github.com/FOGProject/fogproject/issues/3259#issuecomment-7923136911) keep their own `snapinpath`, transport, and SHA-512 contract. An external node keeps its current unavailable-capacity display when FOG has no measurement. [Remote size resolver decision](https://github.com/FOGProject/fogproject/issues/3257#issuecomment-7923136335)

## Filesystem identity and external storage

Use the UUID of the mounted filesystem as the single recorded identity. An installer can read it with the platform mount tools. Reboot or device renumbering can change numeric device identifiers while the filesystem UUID stays the same. If a dedicated disk is removed, an exposed directory on the system filesystem reports that filesystem's UUID and a mismatch refuses a write. An intentional system-disk default records its own filesystem UUID and keeps working.

An external NAS keeps its one legacy default in v1, with its existing NFS and SFTP behavior. Additional pools and storage-side attestation are outside v1. Native and external nodes share the resolver contract.

Root-side exports and the installer-written send entries are the approved trust pieces. Version 1 omits markers, topology records, enrollment state, privileged identity probes, signed move/delete actions, additional ownership or SELinux duties for the export tool, a Linux helper, NAS attestation, and a new HTTPS capture staging route. [Final maintainer decision](https://github.com/FOGProject/fogproject/pull/3265#issuecomment-7925320554)

## Proposed implementation phases

| Phase | Scope and review evidence |
| --- | --- |
| 1 | Add the per-file named schema, default path backfill, shared resolver and transaction to preserve existing assignments when changing defaults. Record old versus new path results consumer by consumer for a single-path install, including legacy aliases. Introduce the direct-read source gate as consumers are converted. |
| 2 | Integrate the accepted installer registration and export pairs. Qualify offline upgrade, an intentional system-disk default, alias preservation, and legacy exports. Apply the identity rule using the mounted filesystem UUID. |
| 3 | Convert FOS/PXE, capture/checkout, multicast, HTTPS and the Capone plugin. Ship the Capone change and pin bump together. |
| 4 | Convert replication, #3261 size/listing, verification, indexing, archives, deletion and status consumers. Preserve snapin and script contracts. Finish the source allowlist and verify all audited consumer results. |
| 5 | Add the Storage Pools tab, image location choice and Move action. Use the existing task-state checks and verify copy–verify–switch–delete, export visibility and Remove restrictions in the browser. |

The maintainer approved implementation once these decisions were reflected in the design. Phase 1 adds the storage foundation. Consumer conversion, NFS exports, web-server send entries and UI work follow the phases above.
