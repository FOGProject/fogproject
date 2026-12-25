# Cross-server inventory observations

A server can send an inventory observation for a host it did not originate. A host created on A may report hardware on B. A and C can both pull the newer observation directly from B while keeping A as the host's origin.

The observation uses the stable origin reference already used for group memberships. The collecting server is stored separately from that reference. Only hardware that this server collected is eligible for export.

The receiver applies a newer observation to an existing authorized host. An equal or older time leaves the current inventory alone. Manual changes use the existing inventory conflict rules. Tags stay local. An older peer can continue exchanging source-owned inventory in the existing format.

An observation of a host that this server does not have is skipped. An observation of a host that the user may not edit is skipped in the same way. The report does not name that host, the other rows of the same apply are written, and a scheduled apply does not pause.

When a server cannot read the columns of its inventory table, the export and the apply stop with 503, and the apply writes nothing.
