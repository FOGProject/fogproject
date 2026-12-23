# Archive and restore operations in Storage Sync Overview

The Image Archive provider reads native generation records from
`imageArchive`. The Image Restore provider reads native requests from
`imageRestore`, including the source generation and the destination image.
Deployment preparation for an archived generation has a separate lifecycle
and falls outside these providers.

The providers use the existing Background Operations snapshot, permissions,
object scopes, filters and per-provider limit. The archive row identifies the
owning node. A restore can refer to that node while its archive record remains
available. Neither record pins a storage pool or persists a completion time
or live progress. The overview can show the archive's recorded state, the
restore's recorded phase and diagnostic, and their creation times.

Each provider reads a bounded result set using native records and indexed
joins. The snapshot performs no filesystem probes. Archive availability means
the native record reports an archived generation.
