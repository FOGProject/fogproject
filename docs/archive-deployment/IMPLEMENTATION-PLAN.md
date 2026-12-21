# Implementation plan

1. **T01–T02** line up the issue, pinned source audit and design review. Open the draft with these documents and request decisions in its description. Keep the issue open with `Refs #3129`.
2. **T03–T04** establish generation metadata provenance, extract the native verified rebuild, and add durable node-local preparation and cleanup. Build admission, reservation and archive-mutation tests along with the lifecycle. Keep archived delivery unavailable until preparation and teardown have end-to-end coverage.
3. **T05–T06** wire native NFS and HTTPS unicast and then multicast. First prove Current behavior at real callers. A session binds its source when assigned to a node. Membership, sender start and termination use that binding across retries.
4. **T07–T09** wire existing web and PXE entry points and task history. Preserve all existing authorization decisions. Complete history for terminal attempts and actual deployments, including safe handling of historical records with no generation evidence.
5. **T10** run the touched automated suites, GitHub CI and the existing lab matrix. Record actual Core and FOS builds and outcomes. Keep the PR in draft pending completed qualification and explicit approval for Ready for review.

For T03–T10, follow the [API router boundaries](ARCHITECTURE.md#api-router-boundaries) and owner checks in the [task tracker](TASKS.md). Trace the existing API and native callers before changing behavior. Include integration tests at the public entry points and use `tests/lib/route-source.php` when a test needs to locate or read router code.

Land reviewable commits by these boundaries in the same draft. Apply maintainer decisions to the linked architecture and track each commit and result in [TASKS.md](TASKS.md). Independent implementation or cross-repository coordination may merit a separate issue. Chunk-store HTTPS streaming, virtual Range handling, changes to the current generation, a replacement Restore flow and a new deployment engine are outside this contribution.
