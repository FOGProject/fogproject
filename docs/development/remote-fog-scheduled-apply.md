# Scheduled selective Remote FOG Apply

A receiver can schedule one host and group Apply per Remote FOG pairing after a successful manual Apply from that pairing. The schedule starts off and runs under the current FOG permissions and site scope of the user who enabled or last edited it.

The default interval is 15 minutes. A receiver starts at most one scheduled data worker at a time. Manual Apply and the scheduled worker share a lock covering the complete export read and destination transaction. Selected groups narrow the write set. The shared Apply service preserves local conflicts, ownership, and links. Unchanged runs update status without a data-change audit entry.
