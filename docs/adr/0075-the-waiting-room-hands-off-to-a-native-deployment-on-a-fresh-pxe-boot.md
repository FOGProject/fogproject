# The Waiting Room hands off to a native deployment on a fresh PXE boot

## Status

Proposed for FOG 1.10. [Issue #4635 and maintainer guidance](https://github.com/FOGProject/fogproject/issues/4635#issuecomment-8257473561)

## Context

Technicians can PXE boot a batch before they know which computers to deploy together. FOG can already boot FOS from a menu without a task and queue native deployments for a selection of hosts. Its task credentials become available with a task. A MAC or SMBIOS match identifies a candidate host record and can be copied.

## Decision

- Add an optional native **Waiting Room** PXE entry, disabled by default. It starts a dedicated FOS mode before task loading, post-init hooks and storage activation. The mode reads hardware identity and uses memory and the network. It leaves local disks untouched, creates no host records and cannot enter deployment in the same boot.
- Show name, model, serial number, MAC address, waiting since and last contact in Task Management. Use **Waiting** and **No contact** for liveness. Selection requires a fresh session, a uniquely matched registered host, verified device identity and operator access to the host. Show unresolved observations as unselectable, with a reason and a link to native registration or host identity resolution. Limit their visibility, intake and lifetime.
- Require a trusted device-to-host binding before issuing a short-lived, single-use waiting boot grant. Bind it to the host, Site and waiting boot. Redeem it atomically for a bounded, waiting-only session. Reject competing claims without replacing a verified session. Protect boot and heartbeat exchanges against impersonation, tampering and replay. Use admission limits per source, Site and server, bounded payloads and short retention. The menu and passive hardware identifiers supply no proof by themselves.
- Feed the selected hosts into the existing immediate deployment dialog for Unicast or Multicast. At confirmation, revalidate session freshness, identity, host and image access, storage eligibility and task conflicts. Use the native task image and, where supported, generation. For bulk Unicast, expose the existing task image override through the shared dialog and selection path where necessary. Multicast uses its native session image and participant tasks. The host's saved image stays as it was.
- Publish a reboot instruction only after the native queue commits. Scope the handoff to the exact task and verified device. On the next PXE boot, verify the device again before releasing that task and then run native boot, check-in, storage and disk guards. A stale, canceled, replaced or unrelated task cannot satisfy the handoff. A waiting client never counts as a multicast receiver. Native admission, start and timeout rules take over.
- Use one small heartbeat request per interval. Start with a proposed 15 seconds, with server-directed pacing, jitter and bounded backoff. At 100 clients that is about 6.7 requests and at most 6.7 last-contact updates per second in steady state. At 30 seconds it is about 3.3 of each. Use an indexed session lookup and a bounded write, with no inventory refresh on each poll. Mark **No contact** after three missed intervals using server time. Use a proposed 30-minute hard lifetime and a two-minute continuous outage limit. The client powers off when either limit is reached, including when no task arrives, and never automatically re-enters the room. Keep stale rows briefly for visibility and then prune them.

## Consequences

The room coordinates selection and reboot. Native FOG owns task execution and multicast. The extra boot gives the normal boot path a fresh opportunity to check identity and task state, and requires firmware to return to PXE for unattended continuation. The room can be deployed per Site. Link speed, AC and battery status, additional readiness states, automatic registration and barcode selection are outside v1. [#4636](https://github.com/FOGProject/fogproject/issues/4636) can ship independently.

## Open for review

- Choose the native trust source. Prefer a provisioned per-device credential bound to the registered host. Require proof of possession in a fresh authenticated exchange at entry and on reboot. Consider managed network attachment only if it can establish an equivalent device binding and protect the exchange. Sites without a qualifying trust path have no selectable sessions. Review which observations can be shown there without disclosing registered host data.
- Confirm where to enforce the task-bound reboot handoff across boot and task entry points, including older FOS. The proposed fallback for an unclaimed handoff is a bounded claim window followed by native cancellation of the still-unstarted task. Review the window against native multicast deadlines.
- Confirm the timing defaults and boot-order expectations after synthetic load and BIOS/UEFI qualification.
