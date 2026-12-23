# Archive and restore operations in Storage Sync Overview

The Image Archive provider reads native generation records from
`imageArchive`. The Image Restore provider reads native requests from
`imageRestore`, including the source generation and the destination image.
Deployment preparation for an archived generation has a separate lifecycle
and falls outside these providers.

Both operations require Storage Sync, Images, Storage Nodes and Storage Groups
view access. Image and storage scopes apply before the snapshot limit. A
restore also requires visibility of both source and target images. If node or
group access is scoped, a row with an unresolvable node or group cannot
establish access.

Image Archive shows the recorded generation and the node and group that own
it. An Archived row indicates that FOG recorded successful archive creation.
The view does not check the underlying archive files. The archive record has
no per-operation diagnostic when it is marked broken.

Image Restore shows the source generation and the new image. A recorded
reconstruction or placement phase is the last state persisted by the
service. Failure text is the diagnostic on the native restore request.
When retention removes the archive record, the request can still be visible
with its image names and phase. Its source storage then displays as
unavailable.

The timestamp in Details is the archive record's creation time or the restore
request time. These records do not persist a finish time, a historical pool ID
or live progress. Each provider reads up to 1,000 of the newest visible rows on
the existing refresh interval. Operation, status and text filters work on that
snapshot.
