# Scheduled selective Remote FOG Apply

A receiver can schedule one host and group Apply per Remote FOG pairing after a successful manual Apply from that pairing. The schedule starts off and runs under the current FOG permissions and site scope of the user who enabled or last edited it.

## Configure a receiver

1. Pair the source in **Remote Servers** and complete a manual **Apply**.
2. Open **Scheduled Apply** on that pairing. Choose the destination site, the resources to apply, and an interval from 5 to 1440 minutes. The default is 15 minutes.
3. Leave source group IDs empty to use all records visible to the pairing token. Enter comma-separated source group IDs to narrow the selection. For example, with groups `17, 24` and both resources selected, the receiver applies those groups and their visible source hosts, including eligible MACs, inventory, and memberships. Applying only groups or only hosts leaves memberships alone.
4. Choose **Enable scheduled Apply** and save. The card shows the executing user, last attempt, last success, next due time, and permitted result counts.

The worker checks the user's current permissions and sites on each run and again before writing. FOG uses the directory memberships recorded at the user's most recent login. If the user loses access or the pairing or export requires review, a qualified operator can address the cause and save an enabled schedule. Pairing changes require a fresh successful manual Apply. Transient source failures retry with backoff.

## Operation

`FOGSyncReplicator` checks for due schedules on the main server during its normal cycle when the service is globally enabled. A receiver starts at most one scheduled data worker at a time. Manual Apply and the scheduled worker share a lock covering the complete export read and destination transaction for each pairing.

The shared Apply rules preserve local conflicts, ownership, and membership links. A filtered run does not infer that objects outside its selection disappeared from the export. An unchanged run updates status without a data-change audit entry. The audit log attributes changes to the schedule trigger, local operator, and Remote FOG source.
