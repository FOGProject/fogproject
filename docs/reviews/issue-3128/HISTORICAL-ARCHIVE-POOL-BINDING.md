# Historical archive stores

[Maintainer approval](https://github.com/FOGProject/fogproject/pull/3814#issuecomment-8078331591) defines the store identity and the order of the implementation slices.

## Stored identity

An archived generation retains the store where it was captured. Add one nullable `int(11)` column, `imageArchive.iaPathID`, referencing `storageNodePaths.snpID` with `ON DELETE RESTRICT`, like `imageOnNode.ionPathID`. NULL means the node's legacy FTP path and applies to all existing generations. Also use NULL when the selected pool has the node's FTP path. There is one row per `(iaImageID, iaGeneration)`. Keep `iaNodeID` and the relative pending path.

Read the UUID and path from the referenced pool. Prove the UUID locally before touching the store and keep the existing SHA-256 checks for archive chunks and reconstructed files. Move carries archived generations with the image and changes `iaPathID` after the destination is proven. Restore stages and renames inside the historical store and assigns that store to the restored image.

Track statistics by node and store. Use a legacy store key that preserves one row per node for existing installations, keep the store's counts distinct, and aggregate its rows for the node totals. Match actual storage roots when attributing shared stores.

## Implementation slices

1. **Capture prerequisite and schema qualification.** Prove that a capture can land on an additional pool. The [capture prerequisite](CAPTURE-POOL-PREREQUISITE.md) identifies the legacy-root gaps and records the two-engine FK probe. Trace the resolved task path through FOS upload, completion, final move and backup of the preceding generation. Qualify Node deletion with both the existing node cascade and the proposed pool restriction on MariaDB and MySQL before deploying the schema. Keep pool removal blocked while a live or Recently Deleted archive references the pool.
2. **Capture and archive worker.** Record the store while capture hands off the preceding generation. Resolve pending ingest, settle, rebuild and restore by the row's store. Each pass sees only rows for that store. Report the pool ID with each result and validate it on the main server using existing signed node-report ownership checks. Accept a missing pool ID for legacy rows only. Takeover updates node and store together. Restore follow-up locates the participating node records by the selected store.
3. **Archived deployment.** Resolve archived sources in Host, MulticastSession, BootToken, ArchiveUnicast and ImageVerify against the archive row and its open deployment source. Keep Current selection independent. Test unicast, multicast, hostless and PXE, including legacy history while Current uses an additional pool.
4. **Statistics and administrative paths.** Record store-local statistics under the node and store key. Aggregate by node. Preserve the existing reports and coordinate pool deletion and Move with the stored references.

## Pool states and sweep

A disabled pool receives no new archives and refuses deployment and restore with the pool named in the message. Keep its rows and files. If the pool is mounted with the expected UUID, the worker can still settle an already-deleting row so an engine-change job can finish. A missing mount or a wrong UUID leaves placement and archive state untouched until recovery. Pool removal is refused for references in live rows or Recently Deleted.

Sweep is a separate draft. Keep recipes by every node record with a legacy path or pool resolving to the real store, including disabled node records and aliases. The keep list has no `iaPathID` predicate. Include shared chunks, active restores, deployment holds, Recently Deleted and pending directories. Preserve existing deletion ordering and fail closed on incomplete ownership or an active engine-change race. A deleting archive in an engine job must still be able to finish the explicitly authorized deletion on its mounted store.

## Regression matrix

| ID | Case | Expected result |
| --- | --- | --- |
| A01 | Legacy installation with no extra pool | Same archive rows, paths, sweep arguments and deployment root. |
| A02 | Two stores on one node have archives containing the same chunk | Sweep each store, then rebuild both generations and compare the files. |
| A03 | Disabled secondary node record and alias point to one store | Both owners' recipes and chunks survive. |
| A04 | Pending generation belongs to store A while store B runs | B neither settles nor marks A broken. |
| A05 | Old worker or wrong pool ID reports on a managed generation | Reject broken, dropped and other state-changing results. Preserve legacy worker results on legacy rows. |
| A06 | Legacy archive with Current on a managed pool | Unicast, multicast, hostless and PXE deploy from the historical root. |
| A07 | Delete a node with an archive on its managed pool | Prove intended node deletion and restricted standalone pool removal on MariaDB and MySQL before the schema lands. |
| A08 | Takeover between nodes | Node ID and store change atomically. Legacy and managed aliases retain the correct root. |
| A09 | Engine change has an archive on a disabled pool | Mounted store completes the authorized deletion. Absent or mismatched mount leaves the job waiting. |
| A10 | Capture on an additional pool | The new data lands in the pool and the preceding generation keeps its own store. |
| A11 | Restore from the historical store after moving Current elsewhere | Rebuild and rename inside the archive store and record that placement. |
| A12 | Pool with an archive saved in Recently Deleted | Refuse removal and retain the saved reference. |
| A13 | Statistics from the legacy store and two assigned pools | Each store updates its own row and the node view sums the rows. |
| A14 | Disabled, unmounted, wrong-UUID and removed pool cases | Keep rows and data according to the policy above, with no silent fallback. |
