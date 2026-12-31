# The Waiting Room hands off to a native deployment on a fresh PXE boot

## Status

Architecture approved for FOG 1.10. [Maintainer decision](https://github.com/FOGProject/fogproject/pull/4653#issuecomment-8266282978) · [Issue #4635](https://github.com/FOGProject/fogproject/issues/4635)

## Context

Technicians can PXE boot a batch before they know which computers to deploy together. FOG can start FOS without a task and queue a native deployment for selected hosts. Its task credentials become available with a task, so the wait needs a smaller credential of its own.

## Decision

- Add an optional native **Waiting Room** PXE entry, disabled by default. A technician signs in using the native `verifyCreds()` login and its existing lockout. Require the right to deploy and scope to the host's Site. Reuse the native boot transport rules and introduce no per-device credential. An unregistered computer sees the native registration instructions on its own screen.
- After login, Core issues a random token for this waiting boot, stores only its hash, and binds it to the registered host and boot MAC. It grants access only to the waiting session, expires with the wait, and cannot start a task. FOS runs a dedicated mode before task loading, post-init hooks, and storage activation. It reads identifying information and leaves target disks untouched.
- Task Management lists only authenticated sessions. Show name, model, serial number, MAC, waiting since, last contact, and **Waiting** or **No contact**. Selection requires a fresh session for an unambiguous registered host with a usable SMBIOS UUID or system serial number and current operator access. The confirmation checks the host, task type, image, Site, and storage rules again.
- Use the existing immediate deployment dialog and native Unicast or Multicast task creation. Store the chosen image and applicable generation through the native task or multicast session. Preserve the host's saved image. Store the usable UUID and system serial from the waiting boot with each native task in the transaction that creates it. A committed assignment tells the waiting client to reboot.
- At task release, Core compares all recorded hardware values with the current boot. An absent or different value prevents release and logs the reason. Enforce this independently of the configured SMBIOS identification mode at PXE and at direct FOS entry points, such as USB. An older client that supplies insufficient data cannot start a bound task. This catches a shared adapter moved to a different machine. A device that copies both the MAC and all matching hardware values can still receive the task, as with native deployment today.
- Poll every 15 seconds initially, with jitter and a server-controlled interval that can increase. At 100 clients the default costs about 6.7 requests and at most 6.7 last-contact updates per second. Show **No contact** after three missed intervals. End the wait and power off after 30 minutes total or two continuous minutes without the server. The wait does not restart by itself. A task whose host fails to return stays queued until it starts or an operator cancels it.

## Consequences

The extra boot lets FOG apply its normal start and disk checks to a freshly identified host. Firmware must return to PXE for unattended continuation. The Waiting Room does not count as a multicast receiver. Native admission, start, and timeouts apply after the reboot. Link speed, AC and battery status, additional readiness states, automatic registration, and barcode selection are outside v1. [#4636](https://github.com/FOGProject/fogproject/issues/4636) can ship independently.
