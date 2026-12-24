# Background operations in Storage Sync Overview

Storage Sync Overview provides a read-only view of background image work.
Remote Image Synchronization builds on the stored remote-pull status introduced
in #3074. Image Integrity Verification shows the state recorded for an image
on a storage node. Chunk Index Generation shows index availability.
[Image Archive and Image Restore](archive-restore-overview.md) show native
archive generations and regular restore requests.

The Background Operations tab provides operation, status, and text filters.
Its snapshot refreshes every minute while the tab is active. Each provider
returns up to 1,000 rows and the page indicates when the snapshot has been
truncated. Filters apply to the snapshot in the browser.

Providers apply their view permissions and SQL object scopes before returning
rows. Remote Image Synchronization requires Remote FOG Servers, Images and
Storage Groups view access. Image Integrity Verification requires Images,
Storage Groups and Storage Nodes view access. Both require Storage Sync view
access. File-level verification failures stay on the Image Integrity page.

The shared row format includes source, destination, image, stored status,
diagnostic and run timestamps. A provider leaves unavailable fields empty.
Native FOG services continue to schedule and run the operations.

Recorded phases show what a service last wrote. Confirmed activity and progress
depend on fresh daemon telemetry and are future work. The monitor does not
schedule operations or execute controls.
