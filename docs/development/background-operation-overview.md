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

Storage Node Image Replication shows "Waiting to copy" with "The storage pool
/images2 is turned off." when the pool that is selected for the image on the
target node is off, and the node has no verified or expired copy of the current
generation. This reason comes from the settings at the time of the read. It
comes before a stored refusal, and it has no last attempt and no source
generation. An external node and an image that is being moved do not get it.
`StoragePaths::offPool()` is the rule. The Integrity tab of the image uses the
same rule through `StoragePaths::offPools()`.

Recorded phases show what a service last wrote. Confirmed activity and progress
depend on fresh daemon telemetry and are future work. The monitor does not
schedule operations or execute controls.

The summary counts authorized native records by operation before the table
limit. Status and text filters apply to the table. The operation selector
also limits the summary. **Running (last reported)** describes a recorded
phase. Completed and Failed describe applicable retained records. A supported
bucket with no matching records shows zero. **Not available** means the
provider has no source for that count or planned time.

**Next planned check** uses the configured Image Integrity Verification cron
plan and appears only if at least one plan-eligible image and node pair is
visible. Cron is evaluated in the installation's time zone and the timestamp
is rendered in the viewer's time zone. The service determines when a check
actually starts.
