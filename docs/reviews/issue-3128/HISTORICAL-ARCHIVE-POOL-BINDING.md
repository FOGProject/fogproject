# Historical archive stores

> **Status, 2026-12-28: historical record.** The three slices are merged on `working-1.9` (#3969, #3979, #3991). The archive passes for additional pools (#4008, #4013) and the end of the capture refusal (#4018) are merged too. The open boxes below are not open work. The parts about Move are not built.

[Maintainer approval](https://github.com/FOGProject/fogproject/pull/3814#issuecomment-8078331591) defines the store identity and the order of the implementation slices.

## Stored identity

An archived generation retains the store where it was captured. Add one nullable `int(11)` column, `imageArchive.iaPathID`, referencing `storageNodePaths.snpID` with `ON DELETE RESTRICT`, like `imageOnNode.ionPathID`. NULL means the node's legacy FTP path and applies to all existing generations. Also use NULL when the selected pool has the node's FTP path. There is one row per `(iaImageID, iaGeneration)`. Keep `iaNodeID` and the relative pending path.

Read the UUID and path from the referenced pool. Prove the UUID locally before touching the store and keep the existing SHA-256 checks for archive chunks and reconstructed files. Move carries archived generations with the image and changes `iaPathID` after the destination is proven. Restore stages and renames inside the historical store and assigns that store to the restored image.

Track statistics by node and store. Use a legacy store key that preserves one row per node for existing installations, keep the store's counts distinct, and aggregate its rows for the node totals. Match actual storage roots when attributing shared stores.

## Implementation slices

1. **Schema, resolver and reference protection.** Start after [#3918](https://github.com/FOGProject/fogproject/pull/3918) merges into `working-1.9`. Reuse the [capture prerequisite qualification and two-engine SQL probe](CAPTURE-POOL-PREREQUISITE.md). Add the named migration, preserve all existing archive rows as NULL, and normalize a selected pool whose FTP path is the node's legacy path. Use the shared resolver with the recorded node and store, checking pool ownership and local filesystem identity. Qualify the application Node deletion and standalone pool restriction on MariaDB and MySQL, including live placements and Recently Deleted. Extend statistics to the node and store key with legacy row upgrade coverage, then update reporting to sum the stores of the node. Leave managed archive creation gated.
2. **Archived deployment.** Resolve archived sources in Host, MulticastSession, BootToken, ArchiveUnicast and ImageVerify against the archive row and its open deployment source. Keep Current selection independent. Test unicast, multicast, hostless and PXE, including legacy history while Current uses an additional pool. Retain the completed #3129 physical restore and deployment evidence for unchanged paths.
3. **Capture and archive workers.** Record the store while capture hands off the preceding generation. Resolve pending ingest, settle, rebuild and restore by the row's store. Each pass sees only rows for that store. Report the pool ID with each result and validate it on the main server using existing signed node-report ownership checks. Accept a missing pool ID for legacy rows only. Takeover updates node and store together. Restore follow-up locates the participating node records by the selected store. Record statistics per store and preserve recipe protection across all aliases and node records. Remove the managed-capture refusal only after the archive readers, writers, and protections are integrated and qualified.

Use separate draft PRs with English checklists and full applicable CI. LAB runs reuse both existing nodes and preserve PXE entries. Repeat physical hardware cases only where the #3129 evidence leaves a changed path unverified.

### Schema and resolver

- [x] Add the nullable archive pool key, named migration and repeatable upgrade coverage.
- [x] Resolve the recorded node and pool, normalize the legacy FTP alias and validate pool ownership and local UUID.
- [x] Protect live and Recently Deleted archive references during pool removal.
- [x] Qualify application Node deletion and standalone pool restriction on MariaDB and MySQL.
- [x] Migrate statistics to a node and store key and aggregate node totals.
- [x] Publish [schema and resolver draft #3969](https://github.com/FOGProject/fogproject/pull/3969).
- [x] Record the [passing full schema PR CI on `c25e66e90`](https://github.com/FOGProject/fogproject/actions/runs/51946593415).
- [x] Check compatibility with the current `working-1.9`, move the schema PR to Ready for review and post the [English qualification handoff](https://github.com/FOGProject/fogproject/pull/3969#issuecomment-8093086628).
- [x] Confirm that the schema and resolver, including the maintainer's `a06380c7f`, merged as `b8e468d07` and publish [historical deployment draft #3979](https://github.com/FOGProject/fogproject/pull/3979).

On `085867f7d`, the storage-path regression suite passed 76 checks on each of MariaDB 11.8.10 and MySQL 8.0.13. It exercised the application Node deletion route and confirmed that another node's archive survived.

### Historical deployments

- [ ] Bind unicast and task-backed PXE to the recorded archive store.
- [ ] Bind multicast sessions and joins to the same historical source.
- [ ] Bind hostless and Boot PIN deployments to the historical source.
- [ ] Rebuild and serve deployment data on the correct root while preserving holds.
- [ ] Qualify legacy history with Current on another pool and publish the deployment draft with CI.

### Capture and archive workers

- [ ] Pin the preceding generation during capture checkout.
- [ ] Scope ingest, settle and rebuild to one store per pass.
- [ ] Refuse old worker results for managed archives and check reported store identity.
- [ ] Restore and follow on the archive store and update Current placement.
- [x] Exercise the restore publication transaction under MariaDB and MySQL. Cover missing and wrong pool reports, a disabled archive pool, a conflicting Current assignment, and publication with the historical placement.
- [ ] Update takeover and Move references atomically with the owning node or store.
- [ ] Record store-specific statistics, retain sweep protection and allow authorized deletion of mounted disabled archives.
- [ ] Remove the temporary archive-enabled capture guard after integration, then publish the worker draft with CI and LAB evidence.

## Pool states and sweep

A disabled pool receives no new archives and refuses deployment and restore with the pool named in the message. Keep its rows and files. If the pool is mounted with the expected UUID, the worker can still settle an already-deleting row so an engine-change job can finish. A missing mount or a wrong UUID leaves placement and archive state untouched until recovery. Pool removal is refused for references in live rows or Recently Deleted.

The sweep foundation merged in #3915. Keep recipes by every node record with a legacy path or pool resolving to the real store, including disabled node records and aliases. The keep list has no `iaPathID` predicate. Include shared chunks, active restores, deployment holds, Recently Deleted and pending directories. Preserve existing deletion ordering and fail closed on incomplete ownership or an active engine-change race. A deleting archive in an engine job must still be able to finish the explicitly authorized deletion on its mounted store.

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
| A15 | Upgrade existing archive and statistics rows using the named migration, then rerun the migration | Existing archive IDs, generations and data remain on the legacy route. Each previous statistics row becomes the legacy store's row. Migration reruns preserve managed references and totals. |
| A16 | A selected pool and the node's legacy FTP route resolve to the same FTP path | Record the archive as NULL and count that store once. Current's independent assignment stays intact. |
| A17 | Sweep a store with active archive deployment holds and retained Recently Deleted recipes | All protected references survive. Release the hold through normal task completion and verify Current contents are unchanged. |
