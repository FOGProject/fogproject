# Cross-server inventory observations

A server can send an inventory observation for a host it did not originate. A host created on A may report hardware on B. A and C can both pull the newer observation directly from B while keeping A as the host's origin.

The observation uses the stable origin reference already used for group memberships. The collecting server is stored separately from that reference. Only hardware that this server collected is eligible for export.

The receiver applies a newer observation to an existing authorized host. An equal or older time leaves the current inventory alone. Manual changes use the existing inventory conflict rules. Tags stay local.

An observation of a host that this server does not have is skipped. An observation of a host that the user may not edit is skipped in the same way. An observation that this server cannot store, such as one with a wrong time, is still in the report, with its inventory ID at the source and no host. The other rows of the same apply are written, and a scheduled apply does not pause.

When a server cannot read the columns of its inventory table, the export stops with 503. An apply that reads observations or has an inventory row to write stops with 503 too, and writes nothing.

Only beta builds of 1.9 have the older format, in which a row carries every hardware field. A server on such a build does not get a row that another server collected, or one whose last report did not have every field. A report of the FOG Agent has no memory serial numbers, so it is not sent in that format. The value of the column is not sent in its place, because it can come from another server. Update both servers to the same build.

After the upgrade, a host is sent as an observation when it reports its hardware again. The upgrade does not make an observation from the stored columns, for the same reason. It asks the FOG Agent for a new report.
