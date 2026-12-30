# Chunk Index Generation in Storage Sync Overview

The Chunk Index Generation provider lists the state of the manifest files for
an image's current generation on each visible storage node. It reads the
same native index headers and file metadata used by the Image Verify service
to decide when to rebuild an index. The snapshot performs bounded metadata
reads and does not enumerate image folders or hash image contents.

An index is available when every recorded manifest file has a current header.
An outdated header means a rebuild is needed. A missing index on a verified
copy is awaiting an index. This describes the observed files and verification
record. It does not assert that FOG has queued or started a worker. Missing
manifests, inaccessible metadata and nonlocal storage give an unknown index
state. The snapshot reports when indexing is disabled.

The daemon keeps child failures in memory and writes details to its service
log. No durable per-image index success timestamp, error, or live progress is
available to this view. The shared table leaves those values empty.

The provider requires Storage Sync, Images, Storage Groups and Storage Nodes
view access and applies each object's scope before inspecting metadata.
Operation filters and the active-tab refresh use the shared overview.
