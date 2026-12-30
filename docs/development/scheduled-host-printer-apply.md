# Scheduled Host Printer Apply

Use Scheduled Apply on a Remote FOG server card to add direct host printer assignments from that peer. The **Host printer assignments** option is off for new and existing schedules.

1. Complete a successful manual **Apply** for the paired server.
2. Use the remote printer catalog to confirm each source-to-local printer mapping.
3. Open **Scheduled Apply**, select **Hosts, MAC addresses, and inventory** and **Host printer assignments**, then save the schedule.

The worker uses the account that saved the schedule. That account needs the existing scheduled Apply permissions, including `remoteserver.edit`, `host.edit`, and `printer.view`. Host and printer scope are checked again during the write. The source token needs explicit `printercatalog.export` and the existing export permissions. Replacing the token requires a successful manual Apply for the replacement pairing before enabling its schedule again.

The scheduler checks that the host already has a canonical match and that the paired server still exposes the printer through a confirmed mapping. Hosts in selected source groups follow the existing Scheduled Apply selection. The destination uses its own printer IDs. Scheduled additions are non-default and marked as imported so they cannot be forwarded by the destination. Local direct assignments, default printers, printer levels, and printer status retain their existing values. A source removal leaves the destination association in place.

The status shows **Printer assignments added** and **Printer assignments to review**. Review pending mappings in the remote printer catalog. If an imported assignment is removed locally after Apply has recorded it, a scheduled run holds it for review. A fresh manual printer Apply can restore it. An already missing association with no recorded import history cannot be distinguished from a first assignment. The scheduler retries a temporarily unavailable source according to its existing retry policy. A source running an older FOG version without this export reports printer assignments as unavailable.

Use the schedule history and the printer assignment audit entry to verify committed additions. Repeated runs with no changes produce no additional printer assignment audit entry.
