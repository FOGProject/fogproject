# 0080. Imaging and snapins share one host task order

- Status: proposed
- Target: FOG 1.10
- Issue: [#4596](https://github.com/FOGProject/fogproject/issues/4596)
- [Maintainer decision](https://github.com/FOGProject/fogproject/issues/4596#issuecomment-8281772921)

## Context

The boot menus choose what to boot. The Agent and legacy client choose what
can run in the current operating system. They must agree when a host has both
imaging and snapin work. Otherwise a waiting deployment can lose a snapin's
changes when it replaces the operating system, or a reboot can interrupt a
snapin already handed to a client. A deployment also has its own snapins, so
the host alone cannot identify which jobs to cancel.

## Decision

iPXE, U-Boot, the FOG Agent and the legacy FOG Client use a shared Core decision
for deployment, capture and snapins. A running task keeps its turn. Among
waiting tasks, deployment and capture come before snapins. Within the same
rank the oldest task goes first. Task ID breaks ties in creation time.

| Case | Expected decision |
|---|---|
| P01. Snapin running, imaging queued | Let the snapin finish before imaging starts. |
| P02. Imaging running, later snapin | Keep the imaging task and hold the snapin. |
| P03. Deploy queued, later snapin | Keep the deploy first and preserve the later snapin. |
| P04. Deploy waiting for capacity or a native start condition | Hold the snapin until the deploy ends. |
| P05. Capture queued, later snapin | Keep the capture first. |
| P06. Equal rank, arbitrary names | Choose by creation time, then task ID. |
| P07. Deploy submitted after snapins | Cancel earlier queued snapins and preserve running snapins. |
| P08. Capture submitted after queued snapins | Refuse by default. Allow the existing explicit cancellation option. |
| P09. Deploy ends | On the next ordinary authenticated client check-in, reevaluate held snapins. |
| P10. One task | Preserve the native start, permission and response. |

After a successful deployment, the next authenticated check-in for the same
host is sufficient. The legacy client works through one snapin at a time using
its current messages. The Active Tasks list explains which task prevents a
start. Native image, storage, policy and permission checks still decide whether
the selected task can start.

## Task ownership and request binding

New snapin jobs record their native parent task. Canceling a deployment can
therefore cancel that deployment's jobs while preserving separately queued
snapins. Existing jobs with no parent keep their compatibility handling. A
named schema step adds the nullable link, without backfilling ambiguous jobs.
If the database saves the cancellation of a task and the cancellation of its
job fails, neither client may take that job. A retry resolves the same linked
job by task ID. The stored ID survives removal of the task from history. A
bound job with a missing parent cannot fall back to the unbound-job path.

Selection and the identity of an existing task are separate. A task ID or
report token keeps its existing scope. FOS check-in can wait when the shared
order selects a different task. Such a request must never be rebound to a
different image. Legacy FOS lookup for status and terminal reports keeps its
existing behavior. The #4696 protection for running FOS tasks still applies
when a new imaging task is submitted. The conflict admission and confirmed
cancellation paths from #4015 acquire the same host-order lock before taking
native row or port locks.

## Consequences

A later snapin may wait while a deployment cannot obtain capacity. That is
intentional: the deployment still owns the next change to the disk. Canceling
the deployment lets the client reevaluate the snapin. Task names can be edited
without changing the coordinated order. Firmware, Maintenance, independent
software and wider workflow ordering remain separate decisions.

The shared start boundary is the foundation for [#4685](https://github.com/FOGProject/fogproject/issues/4685#issuecomment-8283165320)
and [#4123](https://github.com/FOGProject/fogproject/issues/4123#issuecomment-8281959758).
Task-scoped SSH lifetime and future Maintenance rules are defined by those
issues. This decision covers deployment, capture and snapins.
