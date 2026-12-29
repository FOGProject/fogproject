# Storage resolver regression test plan

FOG issue #3128 · Proposed qualification for `working-1.9` · Baseline `24c5c3fa528cd165699625e56814b12d57f568af`.

[Consumer audit](STORAGE-PATH-CONSUMERS.md) · [Resolver design](STORAGE-RESOLVER-DESIGN.md) · [Final maintainer decision](https://github.com/FOGProject/fogproject/pull/3265#issuecomment-7925320554)

This matrix describes future implementation tests. Use synthetic image data, independent per-test databases and temporary directories. Eventual imaging tests require explicitly expendable disks. All runtime results are pending.

## Phase 1 equivalence and source gate

Create one comparison fixture per converted consumer and trace both results at its normal entry point. Capture the old path or outgoing transport target on the baseline, run the same fixture through the converted consumer, and assert exact equivalence with a single configured path and no image-on-node row. The [consumer census](STORAGE-PATH-CONSUMERS.md) is the tracking list. For each converted row record its case, the observed pre-change result and the assertion for the post-change result. Run this comparison with both ordinary and custom legacy defaults. Verify path and FTP/SFTP values separately where the operation uses different aliases.

| Consumer group | Compare before and after |
| --- | --- |
| Boot, task, capture and multicast | iPXE/U-Boot arguments, hostinfo, NFS root or dev, SFTP checkout source and destination, session sender input, Capone arguments, and the same logical image folder. |
| Image bytes over HTTPS | Authorized file path, chunk-index path, upload staging path and operation result. |
| Node and independent-server replication | Source and target roots, staging paths, hash lookup and prune boundaries. |
| Size, verify, archive and deletion | Local scanner directory, remote SFTP stat path, integrity and index roots, archive/restore folders, and deletion target. |
| Node-wide readers and provisioning | Status/listing roots, external SFTP behavior, and equivalent generated default export behavior. Keep the existing snapin and script results. |

Add a source-lint test matching existing source gates. Refuse storage-node `get('path')` and `get('ftppath')` calls outside the shared resolver and a short, reasoned allowlist for node CRUD, installer registration and image-less callers. Cover equivalent property reads and direct SQL node-root reads where applicable. Distinguish storage-node reads from unrelated model fields. Include one negative fixture that introduces a direct image-consumer read and a positive fixture for each allowlist category.

## Regression matrix

| ID | Coverage and method | Expected result |
| --- | --- | --- |
| S1 | Run CI named-schema cases on the frozen 570 base and supported upgrade. Cover ID/filename match, directory loading, self-guarding rerun, ledger order and fresh install. | Exactly one default per node. Existing paths, image IDs and bytes remain. The named schema step records the main server default and its identity. |
| S2 | Upgrade while a remote node is offline. Bring it back before its installer update, then run its existing registration on its own upgrade. | The existing default is usable on return without admin action or identity confirmation. Registration records its identity. A subsequent identity mismatch refuses writes. |
| S3 | Upgrade a working single-path node with different NFS and FTP/SFTP paths and existing capture configuration. | Existing default and each transport alias work as before without admin action or a marker. |
| S4 | Upgrade a working single-path legacy export setup that the new export-state discovery cannot classify. | Upgrade leaves the existing default usable without admin action. Existing exports and unrelated manual entries stay intact. Ordinary transport errors still propagate. |
| S5 | On a native node switch the default with implicit images, images already explicitly assigned, and images outside the node’s copy scope. Inject a failure during the switch. | Existing default users gain explicit rows for the old path. Existing explicit rows and unrelated images remain untouched. Assignment writes and the default roll back together. New unassigned images use the new default. |
| R1 | Resolve no assignment, valid explicit assignment, missing or foreign pool, disabled path, unavailable or read-only pool, missing export and insufficient free space. | No row uses the default. Explicit failures name the selection and reason. A default-path decoy receives no I/O. |
| R2 | Test Automatic, Default and Specific at image creation and an explicit move. Exercise free-space threshold and an unavailable explicit destination. | Automatic uses an eligible path. Default and Specific preserve their meaning. No read, retry or write selects a different path after failure. |
| F1 | Test native filesystem UUID recording, reboot/device renumbering, a missing or different filesystem at the same path, and an intentional system-disk default. | Compare only the recorded filesystem UUID. A mismatch or unreadable recorded identity refuses writes. An intentional system-disk location continues under the recorded-value rule. |
| F2 | Test symlink and nested pool refusal and a separately mounted capture dev. Cover existing capture protection from #3126. | Unsafe paths are refused, and a cross-filesystem capture does not copy data as a fallback. |
| N1 | Verify RO root/RW dev export pairs, IPv4/IPv6 and supported NFSv3/v4. Repeat root-side provisioning with manual exports present. Remove the export pair for a newly managed pool and attempt NFS and HTTPS writes. | Each path has its pair. Existing export layout and unrelated entries remain usable. Either write transport refuses the newly managed pool that lacks exports. |
| B1 | Test host and hostless iPXE, U-Boot, Capone and location/site choices, plus check-in and session joins. | The existing authorization chooses the node and the shared resolver supplies its image path. Scripts keep their own roots. Capone and the shipped pin match. |
| B2 | Capture via NFS and HTTPS with normal checkout and failed rename. Deploy via unicast and multicast on default and secondary roots. | Capture renames on one filesystem. Failure retains existing data and verification state. The sender and clients use the selected copy. |
| H1 | Exercise Apache and nginx file, manifest and chunk-index reads, and HTTPS upload reset, resume and commit. Cover authorization and existing replication Range behavior. | Use the same image root for file, index and staging operations. Existing endpoint and manifest checks remain effective. |
| P1 | Test FTP push, node pull and independent-server replication with different local assignments, retry, refreshed grant, pruning, staging sweep and a failed transfer. | Each end uses its own path. Existing source authorization and generation/manifests remain enforced. Cleanup affects only the intended copy. |
| V1 | Run sizing, integrity, chunk-index reads and status over two different roots. Exercise image file listings and the separate snapin/script paths. | Size, verification and indexes refer to the correct copy. Existing status authorization and non-image roots remain intact. |
| A1 | Move an image with current and archived generations, including shared archive chunks. Fail before switch and during cleanup after the switch. | Copy current and archives, verify, switch, then remove the prior copy. Before switch the source remains authoritative. After switch cleanup failures retain the verified destination and preserve other images' chunks. |
| A2 | With #3187, reconstruct an archived generation on the serving node for unicast and multicast. Exercise missing chunks, manifest mismatch, insufficient reconstruction space and late joins. Attempt a move while the deploy task is active. | Full verification precedes imaging. One temporary tree per task/session. Current stays the default and is unchanged. The existing deploy task blocks a move until it ends. |
| D1 | Attempt metadata-only and with-files deletion via the existing routes. Repeat on an assigned path and an unavailable assigned path. | With-files deletion targets the intended copy or errors. Metadata-only deletion keeps bytes. Other copies and snapins remain intact. |
| C1 | Race move and capture, deploy or replication in both orders on one image/node pair. Include archived deployment and a concurrent operation on an unrelated copy. | Existing active task rows prevent move startup. The moving state refuses new work with a being-moved error. Unrelated copies are unaffected. |
| X1 | Extend `tests/image-size-remote-master.test.php` and `tests/storagenode-external.test.php` from #3261 with native and external remote masters, different assignments, incomplete SFTP scan and recovery. | The shared path seam supplies the correct roots. Failed scans preserve size, successful scans update it. Existing external image/snapin lists, empty logs and unavailable capacity semantics hold. |
| X2 | Preserve an existing external default and attempt to configure or resolve a second external pool. | Existing workflows keep current behavior without filesystem attestation. External NAS accepts only the legacy default. |
| X3 | Exercise #3259 snapin hashing when metadata, master or path changes and when reading fails or metadata changes mid-read. | Snapin lookup and SHA-512 remain independent from image pools. Failed or unstable attempts preserve the previous hash. |
| UI1 | Browser test with authorized and read-only users. Visit Storage Pools and confirm state, default, usage and the “not exported” display. Exercise the image location choices and verify the persisted assignment on reload. | Existing permissions apply and legitimate choices resolve as shown. The UI displays export state without writing exports. |
| UI2 | Browser test for Move progress/log, a being-moved refusal, and Remove with each of an image, a generation and an active task. Verify that Remove succeeds only when permitted on an eligible unused pool. | UI calls the normal backend and displays its refusal reasons. No pool can be removed while it holds any of the three references. |

## Upstream test seams and release evidence

- Schema and node views: `schema-named-file.test.php`, `schema-named-runner-db.test.php`, `schema-named-self-guard-db.test.php`, `node-read-views-db.test.php` and `node-read-allowlist.test.php`. CI runs the schema legs.
- Task, exports and content: `host-task-storage-resolution.test.php`, `forced-checkin-keeps-boot-node.test.php`, `capture-verify-handoff.test.php`, `hostless-multicast-join.test.php`, `nfs-exports-dropin.test.sh`, `nfs-preserved-exports-warning.test.sh` and `content-send-installer.test.sh`.
- Transfer and file maintenance: `replicator-newest-copy.test.php`, `image-pull-https.test.php`, `remote-pull-pass-db.test.php`, `image-verify-due-pass.test.php`, `image-chunker.test.php`, `image-archive-restore.test.php` and `filedeleter-retry-db.test.php`.

Use `sh tests/prepush.sh <base-ref>` for source checks and run both PHPStan passes on later PHP changes. Use the existing browser harness for UI coverage and keep per-case results with the implementation phase. [Upstream contributor instructions](https://github.com/FOGProject/fogproject/blob/24c5c3fa528cd165699625e56814b12d57f568af/AGENTS.md)
