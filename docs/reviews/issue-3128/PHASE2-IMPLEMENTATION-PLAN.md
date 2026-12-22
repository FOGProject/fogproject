# FOG #3128 Phase 2 implementation plan

Start the implementation after [Phase 1 PR #3270](https://github.com/FOGProject/fogproject/pull/3270) is merged. Confirm the merge on GitHub, fetch `working-1.9`, and verify that the fetched revision includes the merged storage resolver. Use a separate Phase 2 branch. [Approved design](https://github.com/FOGProject/fogproject/pull/3265) · [Maintainer’s Phase 1 review](https://github.com/FOGProject/fogproject/pull/3270#issuecomment-7927359855)

## Implementation sequence

1. **Qualify installer registration.** Reuse `registerStorageNode()` in `lib/common/functions.sh`, `maintenance/create_update_node.php` and `StoragePaths::recordInstallerUuid()`. Read the UUID of the filesystem backing the configured image path on the native node itself. Use the existing authenticated registration to fill an empty UUID for the matching native default. Cover an offline node during the main-server upgrade, an installer retry and a default intentionally located on the system disk. Keep the configured image root and distinct FTP/SFTP alias intact. An external NAS keeps its one legacy default and uses the existing transport.
2. **Provision exports and send entries.** Extend the installer’s existing root-side NFS and web-server configuration generation. For each newly managed pool, provision an image-root read export and a writable `dev` export on the same filesystem with the existing access rules. Preserve existing export IDs, allocate unique IDs for new entries, and preserve unrelated administrator exports. Emit the installer-owned send entry for the same pool while preserving `FOG_SEND_ROOT` confinement. An existing functioning legacy export remains usable during upgrade. Check repeated provisioning and failure recovery before enabling writes to a new pool.
3. **Apply the node-local write check.** Reuse `StoragePaths::assertFilesystem()` at the existing pool provisioning and write-admission boundaries. A recorded UUID must match the filesystem backing the selected root, or the write is refused. Newly managed pools require their export pair for both NFS and HTTPS writes. A legacy default with an empty UUID keeps its existing behavior until the installer has recorded the identity. Phase 3 connects imaging consumers to the resolved pool and its checks as each consumer is converted.
4. **Support an intentional disk replacement.** Define the operator procedure in the existing root-side provisioning entry point. Identify the node and exact pool, verify the mounted replacement at that path, and explicitly update that pool’s recorded UUID. Keep its path, image assignments and existing authorization. Compare the expected previous UUID when updating the record to detect a concurrent change. Retain the previous record when verification or the update fails. A routine installer run may fill a missing UUID and leaves a recorded UUID intact. Keep the pool’s write check active throughout the replacement workflow. [Disk replacement requirement](https://github.com/FOGProject/fogproject/pull/3270#issuecomment-7926335469)

## Acceptance tests

| Area | Expected result |
| --- | --- |
| Existing single-path upgrade | Existing defaults, aliases, legacy exports and installer registration remain usable. A remote node may be offline during the main-server upgrade and record its local UUID later. |
| Mount identity | Reboot or remount with the same UUID preserves access. A missing mount, unreadable UUID or different UUID refuses writes to a path with a recorded identity. An intentional system-disk default is accepted with its recorded UUID. |
| Export and send configuration | Legacy NFSv3/v4 keep the existing root and `dev` exports. Additional pools are NFSv3 only. Failed pool provisioning leaves the installer running. With export rebuilding disabled, the installer lists the additional roots for manual export and preserves administrator exports. |
| Replacement and interruption | A mismatched disk stays blocked until explicit replacement succeeds. A failed or conflicting replacement leaves the prior UUID and placement intact. An authorized replacement preserves image assignments and passes the write check using the newly recorded identity. |
| External and snapin storage | External NAS continues using its single legacy image default and existing NFS/SFTP behavior. Snapin roots and handling remain independent. |

Start with `storage-paths-db`, node registration tests, `nfs-exports-dropin.test.sh`, `nfs-preserved-exports-warning.test.sh` and `content-send-installer.test.sh`. Add focused tests for the changed provisioning and UUID replacement paths. Run targeted local tests, both PHPStan passes, pre-push checks and the applicable GitHub matrix. Use the existing LAB for mount and transport qualification, with scoped fixtures and recorded Core and FOS versions.

Keep the Phase 2 changes within installer registration, root-side provisioning, and filesystem identity. Consumer conversion, replication, archive reconstruction, and management UI remain in their approved later phases.

## Root-side operation

The installer reads only enabled pools belonging to its own native node address. Before it configures an additional pool, the mount and its `dev` directory must exist and report the stored UUID. The legacy NFS setup runs at its usual point in the installer. A pool step failure is reported and the installer continues without activating the failed pools. With `STORAGE_rebuild_nfs_exports` set to anything other than `yes`, the installer lists the additional roots for manual export and preserves administrator-managed files. The additional pools are **NFSv3 only**. Existing NFSv4 clients continue to use the legacy pseudo-root. [NFSv4 pool follow-up #3322](https://github.com/FOGProject/fogproject/issues/3322)

For planned disk replacement, identify the native node ID and pool ID in the main FOG database before taking that pool out of service. Keep the existing path and image assignments. Mount the replacement and use `findmnt -rn -o UUID --target` on the storage node for both the pool root and its `dev` directory. Both paths must report the same new UUID. Before authorizing the identity change, verify that the replacement contains the expected image data. Run the existing CLI as root on the main server using the identity stored before the replacement and the UUID confirmed on the owning node.

```sh
php <fog-web-root>/maintenance/create_update_node.php replacePoolUuid \
  --nodeID=<node-id> --poolID=<pool-id> \
  --expectedUUID=<previous-uuid> --filesystemUUID=<observed-uuid>
```

The CLI checks the stored UUID again inside the node transaction. The main server also reads the mounted UUID directly if it owns the selected pool. For a remote node, use the result of the root-side mount check on that node. Rerun the installer on the owning node to refresh its managed NFS and web configuration. Check the effective export pair and the UUID before returning the pool to service.
