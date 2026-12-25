# Capture on an additional pool

A capture on an additional pool is a prerequisite for pool-backed archives. On current working-1.9, the capture lifecycle does not establish that property.

- `UploadToken::_offer()` compares the node's legacy FTP and local roots. It does not bind a pool to the capture task.
- `ContentEndpoint::_uploadFolder()` validates the signed request and the native node, then requires the legacy node root. Its pool filesystem check verifies the root it was given.
- `TaskQueue::_lockLanding()`, `_assertNoImageInside()` and `_moveUpload()` use the node's legacy FTP root. `_archiveCopy()` also uses this root for the preceding generation.
- The task records the selected node and the upload token hash. It has no persistent capture pool identity. Reading the image's current assignment independently at upload and checkout would allow the two operations to disagree.

## Proposed capture slice

Persist the resolver's selected pool on the task when admitting a managed capture. A nullable capture pool FK can preserve the legacy contract, with existing in-flight captures staying on their admitted legacy path. Use the existing task ID, node, authorization and token checks. A task that has handed off its capture context keeps that store across retries.

Use the admitted local root and verified mount for the upload worker, the admitted FTP alias for SFTP, and the admitted NFS path for the existing FOS capture arguments. Keep the existing HTTPS eligibility check when the transport paths do not name the same place. Recheck the admitted placement, node, mount and engine before checkout, within the existing landing protections. Fail closed if its store becomes ambiguous or unavailable, preserving the upload and existing Current bytes. A managed capture can park its previous copy on the same store until the archive writer supports the historical binding.

The change would touch the task schema, the storage-node read view and the authenticated upload's root selection. Confirm the capture pin and mixed-version rules before implementation. This is separate from the single new `imageArchive.iaPathID` field that Tom approved.

## Qualification

1. Trace the normal capture admission to FOS or HTTPS staging and checkout on an additional pool. Verify the managed file digest and the legacy decoy.
2. Run the existing image ownership, row-state and checkout regressions. Cover NFS and HTTPS, path aliases, a missing or disabled store, wrong UUID, engine change and a placement change after token issue. Preserve data on every refused or interrupted checkout.
3. Prove an older worker and an existing capture task continue using the legacy root. Preserve task, upload and deployment identities.

## Archive foreign-key probe

MariaDB 11.8.10 and MySQL 8.0.13 were exercised with disposable InnoDB tables and the proposed cascade/restrict topology. Direct pool deletion with an archived generation failed with foreign-key error 1451 on both. Direct Node deletion removed the Node row, its pool and its archive rows on both. An explicit archive-first delete also succeeded and rollback restored all three rows. This proves the modeled SQL topology. The repository-level Node deletion and Recently Deleted cases still belong to the archive schema slice.
