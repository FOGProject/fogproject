# A native Password Reset task can recover a local Linux account

## Status

Proposed for FOG 1.10, [#4372](https://github.com/FOGProject/fogproject/issues/4372). The maintainer assigned the work to @placix, approved the direction and assigned ADR 0087. Implementation starts after maintainer review of this record. Core targets `working-1.10` and FOS targets `master`. [Architecture approval](https://github.com/FOGProject/fogproject/issues/4372#issuecomment-8306826452) · [Storage scope clarification](https://github.com/FOGProject/fogproject/issues/4372#issuecomment-8307110561)

## Context

An authorized administrator needs to recover access to an existing local account on a managed Linux host. The advanced Password Reset task already queues Windows recovery. Core sends the selected Windows account, FOS dispatches the Windows handler, and FOS checks out through the non-imaging task path. Linux currently requires a general-purpose recovery session. A native, bounded task lets FOG apply its existing permissions, scheduling and audit rules and lets FOS contain locally handled secrets.

## Decision

### One native action

Add an explicit Linux variant to the existing Password Reset task. The first release accepts immediate tasks for one registered, non-pending and unambiguously resolved host. Core applies the native task-type right and the host's site scope at creation and checks current authorization and eligibility at release. The common server-side rule applies to every creation path and rejects scheduled, group, debug and unregistered Linux requests. Keep the existing Windows fields, behavior and completion contract. Missing Linux capability or an unrecognized variant refuses the Linux task before disk access. Linux never falls back to Windows.

### One write authorization on the existing task

The existing per-task report token is the credential for requesting a server-side write authorization. Core validates the token and checks the exact active Linux task, registered host, site, current boot instance, FOS capability and native task eligibility. Once FOS confirms an unambiguous target and requests the write, Core atomically consumes the authorization for one attempt. Reuse native task state and the order and conflict rules from [#4596](https://github.com/FOGProject/fogproject/issues/4596). Protect running work. Agree how Password Reset participates in this order while preserving the original scope of #4596. Treat a subsequent boot, report-token refresh, canceled task, stale reply or concurrent request as insufficient to create another authorization for a consumed task. A report, checkout or ambiguous outcome never re-arms a write. A definitive successful authorization is required before FOS opens the target for mutation. Failed, missing or unavailable checks leave the target untouched.

The authorization answers which task Core allowed to attempt a write for the bound host and boot. It uses the existing report-token mechanism. The token is a bearer credential and does not prove physical device identity, attest FOS or protect its delivery over a transport without integrity. A boot identifier expresses a server-side association. Its presence does not establish that the request came from unmodified firmware, boot files or FOS. A known MAC, IP address or inventory match helps correlate a host. Secure Boot of a kernel alone does not establish trust in a separate initramfs or task parameters. Review how supported boot and transport profiles reject tampered instructions, replay and mismatched or untrusted execution contexts using native facilities. The Linux write remains disabled where the required assurance cannot be demonstrated. This ADR introduces neither a second credential system nor a new PKI.

### Local discovery and update

FOS probes in read-only mode without journal or log replay or repair. Use the shared detection from [#4496](https://github.com/FOGProject/fogproject/issues/4496) after merge, including the maintainer's shared single-device Btrfs reader from [#4738](https://github.com/FOGProject/fogproject/issues/4738). Btrfs snapshots of one installation count once. FOS must prove the live writable root and its subvolume separately. The shared read result does not authorize mutation. At the physical console, the operator explicitly selects and confirms the installation and an existing local account, even when only one target is found. Immediately before mutation, FOS verifies that the resolved device, root and account still match. Incomplete evidence, an ambiguous installation or account, unsupported storage and device or path changes stop the task.

Support qualified password-backed local accounts, including an explicitly selected eligible root. A locked root stays locked. Preserve unrelated login policy, account restrictions and other users' data. Directory identities and other account backends are outside this task. Treat the installed system as data. Use qualified FOS-owned tools for an update that preserves ownership, permissions and other needed metadata. FOS generates a temporary password using the operating-system CSPRNG. It ensures the account has to change the password at the next supported login. Where SELinux applies, restore the affected labels using the target policy and verify them before reporting success. Qualify durability, policy compatibility and the actual forced-change path on each supported profile.

FOS displays the password once at the physical console after it verifies the durable change, expiry and required labels. The display has a bounded lifetime and clears accessible terminal state before task exit. A lost display or checkout after the write requires reconciliation. An interrupted or unconfirmed write is never repeated automatically. A follow-up change requires a new, authorized task after the operator has reconciled the previous result.

### Encrypted targets and secret isolation

Open only explicitly selected, qualified LUKS targets with a valid passphrase entered locally without echo. Keep keys, keyslots and volume metadata unchanged. Limit attempts and release only this task's mappings, activations and mounts, including on failure. Refuse an incomplete storage stack or a mapping the task cannot prove it owns. The temporary password, LUKS passphrase and target password hash never go to Core or appear in logs, screens sent to the server, process arguments, audit entries or API data. The hash is persisted only in the target account store.

Disable [Console Preview](https://github.com/FOGProject/fogproject/issues/4012) and [FOS SSH](https://github.com/FOGProject/fogproject/issues/4685) for the entire Linux task. Core refuses screen reports and returns no preview, including for ended tasks. FOS keeps the reporter off and verifies local-only I/O before soliciting or displaying secrets. The native SSH key selector refuses this task and FOS excludes inherited root sessions and debug consoles before entering it. Exclude custom post-init code from the sensitive path. If native console isolation or teardown cannot be established, stop without processing secrets or handing over to another task.

### Result and audit

Core records the requester, host, site, task, times and a bounded outcome through native auditing. Use stable codes for refusal, unsupported configuration, cancellation, failure before change, confirmed change, and an unknown write or display outcome. Exclude local account names, disk selectors and raw diagnostics. Authenticate results for the same task and make result delivery idempotent independently of write authorization. Cancellation before authorization permits no write. After the write boundary, record the actual outcome or retain the unknown state until reconciled. Acknowledging the same result changes neither the account nor the display.

## Consequences

The initial qualification covers Debian and Ubuntu, Fedora and the RHEL family on ext4, XFS, single-device Btrfs, single-PV LVM and qualified LUKS layouts. Support depends on the tested distribution and storage profile, including SELinux Enforcing where applicable. Multi-device Btrfs, complex or incomplete LVM and other unqualified layouts fail closed. Verify existing Windows behavior and mixed-version refusal of the Linux variant.

RAID is a later FOG 1.10 increment in [#4739](https://github.com/FOGProject/fogproject/issues/4739). The first release can proceed independently. Follow-up detection uses read-only assembly on supported arrays. Reset writes require a complete qualified array, protection of its members, and VM and physical Intel RAID qualification coordinated with [#4343](https://github.com/FOGProject/fogproject/issues/4343).

## Alternatives

| Alternative | Trade-off |
|---|---|
| Separate recovery service or credentials | Duplicates native task admission, permissions and audit. |
| General root shell or installed recovery programs | Extends the execution trust boundary and weakens control of secrets, target selection and audit. |
| Web-entered or server-generated password | Makes the browser, transport and server part of the password-handling path. |
| Automatic or remote account selection | Removes the local confirmation that binds the operation to the intended installation and account. |

## Review and delivery

1. Review this ADR before code. Confirm the native boot association and atomic consume semantics, the required transport and execution assurance for each supported profile, and the task conflict policy at the write boundary.
2. Reuse the merged common OS detection and coordinate with the maintainer's #4738 reader. Qualify read-only discovery, then the native Core authorization and bounded FOS update and cleanup on disposable fixtures.
3. Qualify supported distribution and storage profiles, credential and console isolation, interrupted writes, audit, and mixed-version and Windows regression. Use paired Core and FOS Draft PRs. Both implementation PRs require an Access Review before merge.
4. Track RAID and its physical tests separately under #4739 and #4343.
