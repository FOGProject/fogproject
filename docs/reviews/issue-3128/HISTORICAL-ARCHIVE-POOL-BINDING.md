# Historical archive pool binding proposal

Refs #3128 and #3814. Review this design before changing archive code or schema.

## Identity and lifetime

Record a store binding on each physical archive copy when its pending row is created. The binding identifies the storage node and a stable pool ID for a managed pool, with a recorded filesystem UUID as an independent identity check. A legacy store has an explicit legacy binding and a recorded canonical store root and identity. Keep the pending and recipe paths relative to that store. The existing image ID and generation identify the content, and multiple copies can retain distinct store bindings.

Keep the binding when a pending copy becomes archived, broken, deleting or Recently Deleted. Resolve the saved pool ID with the common node storage facilities and prove the root and filesystem identity locally before use. A disabled, missing, replaced or ambiguous store leaves the archive waiting. A path or alias rename on the same proven store can retain the binding. Moving data to a different store needs a dedicated operation that proves the destination bytes and commits the new binding before retiring the old copy. Preserve the recorded reference if a pool is disabled or removed so it cannot be reassigned to an unrelated store.

Deriving the archive root from Current placement would redirect an old generation after a Current move. Persisting a path alone would let a remount or reused path redirect it. The ID and filesystem identity together separate configuration changes from replacement of the physical store.

## Consumers

1. **Capture.** Resolve the selected node and Current pool while the existing capture and ownership locks are held. Copy to the pending path on that store and persist its binding with the archive row and generation. Failed or interrupted work remains with that store for retry and cleanup.
2. **Ingest and claim.** Group work by the recorded store. Require the signed owning node and the expected row, generation and store proof before claiming or reporting. A node alias can take over only when it proves the same physical store and the existing node-report authorization permits it. Update pending state and binding ownership together.
3. **Rebuild and restore.** Read the verified recipe and chunks from the historical store. Check manifests and all file digests there. Resolve a restore destination independently and copy through its existing staging and publish gates. Recheck both identities before publish. Existing ready deployment sources and holds keep their exact root binding.
4. **Archive statistics and retention.** Roll up by proven physical store and count same-store aliases once. Keep references from pending, active, held and Recently Deleted records, including temporarily unavailable stores. Suppress cleanup when ownership or inventory is incomplete. Coordinate cleanup with the separate sweep PR.

## Existing data and rollout

Treat rows lacking a binding as unbound legacy rows during upgrade. A reconciliation pass can use the existing legacy worker root, signed node ownership, pending or recipe evidence and store identity to bind a uniquely proven copy. Leave unresolved rows and their data intact for operator review. Do not copy the current image's assignment into missing historical metadata. Older workers retain the legacy contract during upgrade. Managed archive writes require a worker that understands the durable binding so older workers cannot claim them.

## Approval and qualification

Confirm the persisted fields, the legacy proof and the mixed-version gate before implementation. Cover Current reassignments, duplicate store aliases, disconnects, disabled pools, path reuse with a different UUID, interrupted ingest, ambiguous legacy rows, pending takeovers, restore to a third pool, exact ready deployment sources, holds, and statistics deduplication. Reuse the native #3129 and Phase 4.3 archive evidence where shared paths are unchanged.
