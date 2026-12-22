# FOG #3128 Phase 3 implementation plan

Start implementation after [Phase 2 #3319](https://github.com/FOGProject/fogproject/pull/3319) merges. Branch from the then-current `working-1.9`, record the Core, FOS and Capone revisions, and open a separate Draft PR with auto-merge disabled. Use the consumer inventory in the [approved design #3265](https://github.com/FOGProject/fogproject/pull/3265) and the resolver from [Phase 1 #3270](https://github.com/FOGProject/fogproject/pull/3270). This plan was checked against upstream `bbe7219123402049cad760176d65ed449d1489f5` and Phase 2 candidate `14149989943cf9c91f551f47bdd5cd5846b3d06c`.

## Implementation sequence

1. Reconcile the imaging consumers with the post-merge source. Trace authorization, storage group and node selection, the image or archived generation selected, and the transport field used by each caller. Capture baseline output from one native default with distinct local and FTP/SFTP paths and one legacy external node.
2. Resolve the image against the selected node with `FOG\Util\StoragePaths::resolve(Image, StorageNode)`. Pass its filesystem path to the NFS or local consumer and its FTP/SFTP alias to the existing transport. Preserve existing authentication, node and capacity selection, short-lived task credentials, and artifact validation. At an unavailable explicit assignment, surface the existing task or request error and never switch roots. Apply the Phase 2 mounted-UUID and export checks at write boundaries.
3. Convert FOS and PXE parameters in `packages/web/src/Boot/IpxeBootMenu.php` and `BootMenuBase.php` and the task handoff in `packages/web/src/TaskHandling/TaskQueue.php`. Verify that capture staging, checkout, verification and final promotion agree on the task's node and pool. Exercise failures before write and before promotion. Preserve the existing capture and file replacement protections. Trace the approved FOS pin and only coordinate a FOS change if the existing path contract needs it.
4. Convert `packages/web/src/Service/MulticastManager.php` and the matching boot and join paths. Bind the sender and participating clients to the authorized session source already selected by FOG. Fail the affected session if the explicit source cannot be read. Preserve existing group and session handling.
5. Convert imaging lookups and delivery in `packages/web/src/Net/ContentEndpoint.php` and its callers. Pass the correct pool-relative mapping to `ContentSender` through the installed server allowlist. Preserve authorization and path confinement for reads, uploads and resumed transfers. Keep the snapin transport and path independent.
6. Convert Capone's standalone boot and imaging consumers in its own repository. Test the plugin with Core, then include its immutable pin bump in the Core release that activates the resolver conversion.

The archive deployment selectors and holds from [#3320](https://github.com/FOGProject/fogproject/pull/3320) are part of the baseline. Retain the selected generation, archive source and lifetime protections across boot, queue, multicast and delivery. Keep archive reconstruction coordination under [#3187](https://github.com/FOGProject/fogproject/issues/3187). Replication and image size belong to Phase 4. Administration and image moves belong to Phase 5. Additional pools use NFSv3 while [#3322](https://github.com/FOGProject/fogproject/issues/3322) is open.

## Validation and review

| Area | Evidence required |
| --- | --- |
| Legacy selection | Compare before and after results for each converted consumer, including default paths, separate aliases, external nodes, node and site selection, and the same authorization results. |
| Boot and deployment | Extend the boot-menu, host-task storage resolution, content-token and site-selection suites. Verify no file from another pool or generation is served and the task fails cleanly when its assigned pool is unavailable. |
| Capture and checkout | Extend capture verification, newest-copy checkout and task handoff tests. Confirm the same node and pool through staging, verification and promotion, including error and retry paths. |
| Multicast | Extend session, host-info and sender regressions. Confirm source consistency for sender and clients across both IPv4 and IPv6 cases already supported. |
| HTTPS | Extend `content-endpoint.test.php`, `content-endpoint-upload.test.php` and `content-sender.test.php` for two pools, wrong UUID, explicit assignment failure, isolation, and separate snapin storage. |
| Archive and Capone | Keep archive deployment hold and source regressions green. Exercise Capone with legacy and explicit placements and verify the bundled pin resolves to the tested commit. |
| Live qualification | Use the existing LAB pair and expendable imaging fixtures for native single-path and multi-pool NFSv3 deploy, capture, multicast and HTTPS as applicable. Record the deployed Core, FOS and Capone revisions, each actual client path and cleanup outcome. Preserve the documented legacy NFSv4 checks. |

Review the changed call sites against the census, run scoped tests and pre-push checks, and verify CI on the exact current PR head. Link the evidence and record any image path consumer deferred under the approved phase boundaries.
