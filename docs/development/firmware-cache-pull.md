# Firmware cache pull and offline mode

The [initial scope](https://github.com/FOGProject/fogproject/issues/3192#issuecomment-7891344415) targets FOG 1.9. The [follow-up](https://github.com/FOGProject/fogproject/issues/3192#issuecomment-7891948142) adds a manual **Fetch approved firmware** action to the same change.

## Architecture

- FOS already asks its FOG server for LVFS metadata and CABs. `FirmwareCache::resolve()` checks the running task and its local firmware approval before serving a CAB. The cache uses `/opt/fog/firmware`; FOS verifies the LVFS signature and the expected CAB SHA-256. Firmware approval and model policy remain installation decisions on the server that runs the task.
- #2874 adds CAB delivery from a configured site storage node. It does not publish the main server's metadata pair to an independent FOG server. Disable the site-node offer in offline mode so FOS uses the local server's cache.
- Use the confirmed HTTPS pairing, pinned transport, and scoped `imagetransfer.pull` Bearer credential for a read-only cache manifest and files. A manifest covers only the metadata pair and CABs. Validate names, lengths and SHA-256 values before publishing. The destination stages the transfer on the cache filesystem, then switches the active generation in one operation. Missing CABs on the source are valid and visible on the destination. Existing local CABs remain available unless a source CAB supersedes the same name. A local metadata pair that is newer than the source's pair is kept. A pull downloads every source file again and keeps the previous copy for a while, so allow about twice the cache size on disk.
- Treat the readiness display as an availability check. Distinguish missing files, bad hashes and malformed metadata. FOS continues to establish vendor trust and hardware compatibility.
- Approving a release currently saves a decision. A CAB reaches the existing cache only when requested during a firmware task. Add **Fetch approved firmware** as an explicit action, using the stored CAB name and SHA-256 in each local approved decision. Reuse the CAB cache check, download, lock and #3200 retry window after the independent UI authorization. FOS still goes through its task gate.
- #3184 has landed on `working-1.9`. Its `BackgroundOperationProvider` reads recorded status and applies the viewer's permissions. The manual pull records its end result under the existing Remote FOG Server audit action. A future provider can use those recorded outcomes without coupling the transfer to the overview or reporting unconfirmed running activity.

## Operation

1. On the source, approve the required releases and click **Fetch approved firmware**. The source also needs the LVFS metadata pair already in its cache from normal firmware task use.
2. On the destination, open **Remote FOG Servers** and click **Pull firmware cache** on the enabled, confirmed HTTPS pairing.
3. Check **Firmware Releases** for metadata age and approved releases with missing or invalid CABs. Enable **FOG_FIRMWARECACHE_OFFLINE** in the **Firmware** settings when the site should use only its local cache.

The setting defaults to off. A manual pull remains available in offline mode while the peer is reachable. FOS keeps the same task and cache protocol.

## Work and validation

- [x] T01 Audit the issue, both maintainer decisions, the native cache, node delivery, remote pairing, approvals and model policy.
- [x] T02 Transfer a complete cache manually, including a consistent metadata pair. Preserve the active cache on any failed transfer.
- [x] T03 Add the default-off setting. Confirm zero LVFS calls for offline metadata and CAB hits, misses and bad local files.
- [x] T04 Show metadata age, local CAB count, and missing or invalid CABs for approved releases.
- [x] T05 Preserve FOS verification and all task and policy gates. Check pairing/token denial, malformed manifests, bad digests, and interrupted bodies.
- [x] T06 Check #3045 and merged PR #3184. Keep terminal outcomes in the existing audit trail for a future read-only provider.
- [x] T07 Test first and repeated pull, unreachable peer, partial transfer, corrupt CABs and metadata, last-cache preservation, offline mode, baseline behavior and approval isolation.
- [x] T08 Server qualification on two independent lab servers. The native HTTPS pull and repeat pull preserved the SHA-256 of both metadata files and the LVFS CAB. The isolated destination retained the cache and reported a deliberately missing approved package.
- [ ] T08 Physical FOS firmware inventory and an approved update on suitable test hardware.
- [ ] T09 Verify current upstream compatibility, run GitHub CI, and keep the PR in draft pending qualification and review.
- [x] Test **Fetch approved firmware** with approved, excluded and cleared decisions; valid existing CABs; missing or corrupt CABs; a failed fetch and retry suppression; and offline mode with zero egress. Check that approvals and model policies remain intact.
- [x] In the lab, populate an approved CAB through the Firmware page before pulling. Repeat the fetch and compare cache hashes. Verify the offline action refuses the fetch and that the isolated destination retains its published cache.
- [x] T10 Keep the firmware export in the v1 OpenAPI contract.
- [x] T11 Skip invalid source CABs and require a valid metadata pair.
- [x] T12 Allow the manual pull and prefetch to run without the PHP execution time limit.
- [ ] T13 Requalify the review changes and verify GitHub CI.
