# Capture on an additional pool

> **Status, 2026-12-28: historical record.** The gaps below are closed on `working-1.9`: #3918 pins a capture to its pool. #4018 replaced the refusal in C08. FOG now admits a capture with archives on. The one exception is a remote storage node that does not report archive support for pools.

A capture on an additional pool is a prerequisite for pool-backed archives. On current working-1.9, the capture lifecycle does not establish that property.

- `UploadToken::_offer()` compares the node's legacy FTP and local roots. It does not bind a pool to the capture task.
- `ContentEndpoint::_uploadFolder()` validates the signed request and the native node, then requires the legacy node root. Its pool filesystem check verifies the root it was given.
- `TaskQueue::_lockLanding()`, `_assertNoImageInside()` and `_moveUpload()` use the node's legacy FTP root. `_archiveCopy()` also uses this root for the preceding generation.
- The task records the selected node and the upload token hash. It has no persistent capture pool identity. Reading the image's current assignment independently at upload and checkout would allow the two operations to disagree.

## Approved capture slice

[Maintainer approval](https://github.com/FOGProject/fogproject/pull/3814#issuecomment-8078767379) places this work in [capture PR #3918](https://github.com/FOGProject/fogproject/pull/3918) before the archive changes. Its merge into `working-1.9` is the gate for starting the archive implementation.

- Store the capture pool on the task when admitting it, in the same write as the selected node. The server resolves the placement. Requests do not accept a pool ID or path. The nullable task column references storageNodePaths.snpID with ON DELETE RESTRICT. NULL keeps existing tasks on the legacy route.
- Pool removal refuses while an active task references the pool. The removal transaction clears references from finished tasks before deleting the pool. A placement retained in Recently Deleted still blocks removal. A competing admission must not be able to publish a task on the removed pool.
- Keep the upload token's task, node, state and expiry checks. Select the local upload root from the task pin. The pinned pool must be enabled, owned by that node and mounted with its expected UUID. Use the same admitted store for FOS NFS and the SFTP checkout alias.
- Before the first checkout rename, recheck node, pool, engine, mount and current image placement under the existing locks. Refuse changes, leave the upload and existing Current bytes intact, and report the upload location when placement has changed.
- Refuse a managed capture if the image keeps archived generations until the archive slice lands. Reject admission on a node that predates pinned capture support. Legacy tasks and pool captures with archives off follow their existing capture policy.

## Capture qualification

| ID | Regression |
| --- | --- |
| C01 | Native NFS and HTTPS captures on an additional pool write and promote their expected bytes. The legacy decoy is unchanged. |
| C02 | Path aliases select the same store. Disabled, absent, foreign and wrong-UUID pools refuse without fallback. |
| C03 | Moving the image or changing its engine after admission prevents checkout before the first rename. The old file and upload remain available. |
| C04 | Existing NULL-pin tasks keep their legacy route. An older node cannot receive a managed capture. |
| C05 | Removing a pool with active capture tasks is refused, including capture admission racing with deletion. |
| C06 | Removing a pool after capture completes clears finished task references inside the removal transaction. |
| C07 | A WIM capture uses the admitted store through upload and checkout. |
| C08 | A managed capture with archives enabled is refused before an upload is issued. An otherwise equivalent capture with archives off proceeds. |
| C09 | Delete an image placed on an additional pool through the application. While Recently Deleted retains its placement, pool removal refuses and the retained image stays restorable. |

Reuse the [#3918 LAB results](https://github.com/FOGProject/fogproject/pull/3918) and the [full CI on `43fc4670f`](https://github.com/FOGProject/fogproject/actions/runs/51871357341). The follow-up passed 158 checkout and 118 endpoint checks on LAB-NODE and 214 archive-ingest checks on LAB-MASTER with the normal unprivileged worker. Checkout used disposable MariaDB state, real files and an SFTP double. The WinPE case exercised protocol handling and staged WIM promotion without a physical boot. A native LAB-NODE probe verified UUID and alias predicates. These results qualify the capture prerequisite and unchanged ingest behavior. Archive creation on an additional pool and historical routing remain in the archive matrix.

## Archive foreign-key probe

MariaDB 11.8.10 and MySQL 8.0.13 were exercised with disposable InnoDB tables and the proposed cascade/restrict topology. Direct pool deletion with an archived generation failed with foreign-key error 1451 on both. Direct Node deletion removed the Node row, its pool and its archive rows on both. An explicit archive-first delete also succeeded and rollback restored all three rows. This proves the modeled SQL topology. The repository-level Node deletion and Recently Deleted cases still belong to the archive schema slice.
