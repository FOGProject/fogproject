# Background operations in Storage Sync Overview

Storage Sync Overview provides a read-only view of background image work.
Remote Image Synchronization builds on the stored remote-pull status introduced
in #3074. Image Integrity Verification shows the state recorded for an image
on a storage node. Chunk Index Generation shows index availability.
[Image Archive and Image Restore](archive-restore-overview.md) show native
archive generations and regular restore requests.

The Background Operations tab is a standard table (`$.fn.registerTable()`) with
infinite scroll. It searches and sorts the snapshot in the browser. The
Operation and Status selects above the table filter it too. The tab reads the
snapshot when it opens and every minute while it is active. A failed read
empties the table, which then says so. Each provider returns up to 1,000 rows
and the page indicates when the snapshot has been truncated.

Providers apply their view permissions and SQL object scopes before returning
rows. Remote Image Synchronization requires Remote FOG Servers, Images and
Storage Groups view access. Image Integrity Verification requires Images,
Storage Groups and Storage Nodes view access. Both require Storage Sync view
access. File-level verification failures stay on the Image Integrity page.

The shared row format includes source, destination, image, stored status,
diagnostic and run timestamps. A provider leaves unavailable fields empty.
`lastAttempt` and `lastSuccess` are `Y-m-d H:i:s` in the time zone of the viewer,
or null. The table sorts by them. `lastAttempt__display` and
`lastSuccess__display` hold the text that it shows.
`BackgroundOperationOverview::row()` drops a key that its defaults do not name.
Native FOG services continue to schedule and run the operations.

Recorded phases show what a service last wrote. Confirmed activity and progress
depend on fresh daemon telemetry and are future work. The monitor does not
schedule operations or execute controls.
