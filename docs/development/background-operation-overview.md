# Background operations in Storage Sync Overview

Storage Sync Overview provides a read-only view of background image work.
Remote Image Synchronization builds on the stored remote-pull status introduced
in #3074. Image Integrity Verification is the second operation and uses the
verification state recorded for an image on a storage node.

Each provider applies its operation and object permissions before returning
rows. The page consumes a shared row format for the operation, source,
destination, image, recorded status, diagnostic, and run timestamps. A provider
leaves unavailable fields empty. The page uses a single refresh loop for the
background operations view. Native FOG services continue to schedule and run
the operations.

Recorded phases show what a service last wrote. Confirmed activity and progress
depend on fresh daemon telemetry and are future work. The monitor does not
schedule operations or execute controls.
