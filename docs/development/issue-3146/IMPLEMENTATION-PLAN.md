# FOG #3146 — Implementation plan

**Target** · `FOGProject/fogproject:working-1.9`. Initial audit `a36153f5d20f9515aaf6e7cd036836296f220fe2`. Router integration revalidated at maintainer merge `3e3bed171af78284bd23e89b2460e97fce148726`. Draft branch `issue-3146-temporary-firmware-hosts`. See [architecture](ARCHITECTURE.md) and [qualification plan](TEST-PLAN.md). This revision is documentation only.

## Draft PR checklist

- [x] T01 — Upstream architecture and dependency audit. Pin Core and FOS sources, review both issue threads, check related PRs, and identify native integration points.
- [x] T02 — Temporary maintenance host lifecycle design. Review the allowlist, native MAC ownership, leases, reboot states, and disposal criteria.
- [x] T03 — Security, authorization and site scope design. Review protected boot, separate task permissions, guard points, and approval enforcement.
- [x] T04 — Database and upgrade compatibility design. Document the ADR 0064 per-file migration format, safe defaults, constraints, and retained evidence.
- [x] T05 — Regression and hardware qualification plan. See the [test matrix](TEST-PLAN.md).
- [x] T06 — Maintainer architecture review. Acceptance and final decisions recorded in #3146.
- [x] T06a — Upstream integration and baseline revalidation. Synchronize Core, audit FOS, revalidate the native cache and local approval paths, and record baseline tests and the prior hardware evidence.
- [x] T07 — Temporary maintenance host implementation. Add the named schema step, MAC reservation and idle cleanup, regular-assignment guards, and automated lifecycle coverage. Record CI for the exact revision in Draft PR #3182.
- [x] T08 — Firmware inventory and availability checks. Add independent menu switches and an inventory metadata-only variant with authenticated reports.
  Before the first caller of `Host::reserveMaintenance()`, T08 also does these:
  - Hide temporary hosts from host lists, pickers, counts, ping and the REST API.
  - Refuse them in agent enrollment, so an agent does not bind to one.
  - Close the registration race: a registration that checked the MAC before a reservation took it must change neither record. Today `Host::save()` writes the MAC as an upsert.
  - Let an administrator release a reservation. Today a delete is refused, and only the expiry removes it. A site that holds a reservation cannot be deleted either, and the message names an assignment.
- [ ] T09 — Firmware update authorization and approvals. Wire explicit release approval, task/content authorization, capability gating, and existing safeguards.
- [ ] T10 — Reboot persistence and task continuation. Bind staging and readback to the same attempt, with a protected resume path and no repeated write.
- [ ] T11 — Audit persistence and abandoned session cleanup. Ship the finalizer, site-scoped audit access, and bounded cleanup with recovery for uncertain writes.
- [ ] T12 — Automated regression tests. Exercise real callers, concurrent transitions, failure injection, and mixed-version behavior.
- [ ] T13 — Hardware qualification. The five physical read-only PXE cases passed. The sole open case is a native write and reboot on a device with Capsule-on-Disk and an applicable update. See the [test matrix](TEST-PLAN.md#t13-physical-results-and-remaining-cases).
- [x] T14 — Documentation and final integration review. Record the operator settings, authorization, HTTPS boot and recovery requirements, matched Core/FOS revisions, existing registered-host results, and the final Core verification.

## Database and upgrade contract

Follow ADR 0064 as amended by #3195, available on `working-1.9` through #3196. Each future migration goes in its own `packages/web/commons/schema-named/<id>.php` file and returns exactly one step array. Keep the existing `packages/web/commons/schema-named.php` unchanged and positional schema frozen at 570. [ADR 0064 amendment](https://github.com/FOGProject/fogproject/blob/f23f9df7f291863bf76b9536c54130b0486a1f64/docs/adr/0064-a-schema-step-after-570-is-named-and-the-database-records-each-id.md#amendment-2026-12-20-3193-one-file-per-step) · [Merge to working-1.9](https://github.com/FOGProject/fogproject/pull/3196)

Use an immutable lowercase `gh3146-<slug>` ID of at most 64 characters. Match the filename stem and place the `id` entry on its own line for installer discovery. Declare actual dependencies in `requires` using IDs already available on the target branch. The `run` closure returns SQL statements that are safe to run again. Check `information_schema` before an `ALTER` and guard creates or inserts where applicable.

Regenerate the schema manifest and adjust the OpenAPI contract if any safe read-only state is exposed. Verify fresh install, upgrade from supported Stable and current Beta, repeat upgrade, and interrupted schema-step recovery. Existing hosts get a normal classification by default. Existing native firmware settings, MACs, decisions, offers, and task rows need no backfill or reclassification. Each new switch has a false default and is false when absent. Missing schema, unsupported runtime, or failed persistence keeps the new operations unavailable.

Proposed storage uses an immutable maintenance flag on the native host, a maintenance session with one live reference per host and canonical boot MAC, and durable attempt/result records with site scope independent of the host. Store the exact task and attempt correlation, transition times, disposition, and a deduplication key. Keep report/content credentials in existing task-bound storage where applicable, with expiry and revocation. Index active session lookup, stale state/deadline scanning, and site/time history. Store immutable terminal evidence without a cascading host dependency. Use native audit for scoped events and reporting integration, with separately retained result evidence if the audit header cannot carry the required snapshot atomically. Identify event types and retention limits at review.

Use InnoDB transactions and the existing normalized unique MAC key for create arbitration. Include session and task association in the admission transaction. Establish lock order for session ownership, task transitions, write admission and finalization. Retain the single registered-host MAC ownership semantics when either registration or maintenance wins the race. Prevent partially created hosts and queued tasks that lack a matching maintenance session. Keep active session state and historical evidence separate so a subsequent session may reuse a released MAC. If native association cleanup emits nontransactional hook side effects, commit the authoritative state first with retryable work tracked durably, and verify plugins cannot acquire or retain unrelated references.

## Review and sequencing

T06 was accepted with the site, native boot proof, reboot, cleanup, and audit decisions recorded in the architecture. T07 establishes the default-off reservation, native MAC arbitration, regular-assignment refusals, and expiry of idle reservations. T08 will connect the read-only menu and report flow to ADR 0044. [Maintainer decision](https://github.com/FOGProject/fogproject/issues/3146#issuecomment-7993109791)

After review, sequence schema and host admission first, then read-only firmware tasks, then protected update authorization and continuation, then terminal evidence and cleanup. Integrate affected tests with each change. Keep the new settings inert until the applicable server and FOS contracts are wired end to end. Separate the FOS changes in a companion PR if needed and document which released build enables the Core switch. Older FOS remains supported for the existing behavior it already implements. Temporary operations require capability support, and an incompatible or mixed pair must refuse them before launching work. Turning flags off blocks new grants, permits authenticated recovery of in-flight results, and retains audit data. A server downgrade with live temporary records could bypass lifecycle guards. Require drained or reconciled sessions and removal of disposable hosts before a downgrade. Never drop audit as part of rollback.

For T07 and T11, locate API-specific admission, association, and cleanup checks in the [router concerns identified in the architecture](ARCHITECTURE.md#native-integration-points). Preserve the public `Route::` forwarders and private scope state. Keep shared lifecycle checks at the native call paths so the iPXE flow and non-API callers also enforce them. Exercise the real public entry points for T12. If a router test reads source, use `tests/lib/route-source.php` to find the owning class.

Use source checks and targeted upstream suites, and both upstream PHPStan passes for PHP changes. For future schema changes run `tests/schema-named-file.test.php`, `tests/schema-named-self-guard-db.test.php`, and `tests/schema-local.sh` on the schema candidate. Run `tests/prepush.sh` at the upstream-required pre-push stage for the implementation. Use CI for the full suite and document upstream baseline failures separately if observed. Preserve known-current checkouts and avoid obsolete intermediate test-version migrations. Final PR documentation should provide settings and RBAC, an operator guide to session recovery and auditing, the FOS compatibility statement, the `Docs:` line, and screenshots if an operator UI changes.

## Evidence at the proposal stage

### T07 lifecycle

Core baseline `b5a84e5024f96c2af665efb97f0ef6ea87783121`. The named migration creates an immutable maintenance marker and site snapshot on a native host. `FOG_FIRMWARE_MAINTENANCE_HOSTS` defaults to off. Where sites are active, `FOG_FIRMWARE_MAINTENANCE_SITE` names the serving site. Admission requires the technician's Inventory task permission and a free boot MAC, and refuses existing pending associations. The transaction reserves the MAC and writes the native site membership and audit record.

The scheduler reuses the ADR 0044 idle deadline for reservations without a task. T08 connects the reservation to authorized read-only tasks and their boot tokens. Firmware-write authorization, post-reboot verification, and timed cleanup of started attempts follow in T09–T11. An older FOS sees the existing registered-host task protocol during T07.

### T08 inventory and availability

The two unregistered menu entries default to off. Both queue native task type 29 and bind its existing ADR 0044 boot proof to the reserved MAC and serving site. Inventory scans installed versions. Availability adds a checked-in, metadata-only POST to the native firmware cache and uses FOS's existing verification and offer reporting. The two operations grant no CAB access. Serving peers and the native registered-host firmware path retain their existing authorization.

Use the FOS companion build before enabling the entries. Existing FOS images omit the maintenance boot proof on their Inventory check-in. The administrator's Temporary Firmware Maintenance view shows the read-only report and releases idle or ended reservations. Live tasks use native cancellation before release. A queued or running task ends as No Report 24 hours after its last check-in, or 24 hours after it was made when it never checked in. The scheduler then removes the ended host and releases its MAC: 24 hours after the task ended when it completed, stored a report, or was an update that FOS refused before a write (`unwritten=refused` on `Post_Wipe.php`, which ends the task as Failed); otherwise at once. An update with a write grant keeps its own deadline (T11). [FOS companion source](https://github.com/placix/fos/commit/dff00538e8fd831cc610059cbceb67a18fdbced7)

T08 was validated on Core `7279581370d49115d6f9b2989d6f4b9e90501da4`. Seven local suites passed 406 checks and GitHub passed 11 jobs and skipped two. The maintainer verified the web pages on a LAB server. Real PXE and hardware qualification remain in T13. [CI](https://github.com/FOGProject/fogproject/actions/runs/51414587010) · [Maintainer validation](https://github.com/FOGProject/fogproject/pull/3182#issuecomment-8005240266)

On LAB installations that already applied the earlier `gh3146-maintenance-inventory` step, the existing menu entries retain their older iPXE text. To pick up the corrected text on those installations, remove only `fog.fwmaintenance.inventory` and `fog.fwmaintenance.availability` from `pxeMenu` and the matching `gh3146-maintenance-inventory` record from `schemaNamedSteps`, then run the updater. Fresh installs and upgrades that never applied that development migration need no manual step.

### T09 write authorization

Type 30 enters through a separate authenticated action and its own default-off switch. Admission checks the native Firmware Update task permission, pending-host refusal, and the server-configured site. It uses the native hardware model catalog for the reported device without using SMBIOS to identify a host. The update mode requires authenticated HTTPS to FOS. A plain HTTP iPXE boot can still use the server's native HTTPS and pin handoff. Older FOS images do not dispatch the new update mode.

The FOS companion for this mode uses the native signed metadata, CAB verification, and firmware safety checks. It calls fwupd only after the serving server grants the exact package over its verified or pinned connection. A denied or lost grant response leaves that package unwritten. [FOS companion source](https://github.com/placix/fos/commit/e3d4d596afa0501b5ef75fa010a34d24f538f297)

Bind a candidate to one live type 30 attempt and its exact ADR 0044 boot MAC and serving site. Establish the full device GUID set for that candidate from the session's validated release metadata and device evidence before checking the local approval. A CAB request may identify an already bound candidate. It cannot narrow the GUID set or replace the version, name, or digest. Pass the bound facts through the native release and model policy. A CAB already in the cache still needs a current approval for the exact release and bytes. Use the serving server's active cache only. Keep the peer pull and the registered-host resolver on their existing credentials.

Check the approval again immediately before granting a write, after FOS completes its native verification and safety checks. Reevaluate the native window and concurrency limit for that grant even if check-in already succeeded. Serialize the capacity check and durable reservation with the native writers that share the cap. A grant needs a single attempt epoch and must prevent a replay from staging twice. Keep the action disabled until the single-write and verification-only recovery path is available. The read-only paths can remain independently enabled.

Local preparation passed 421 checks in seven suites covering temporary release approval, model policy, firmware hold, cache, the cache endpoint, and the native registered-host approval paths. Both PHPStan passes and the source checks passed. T09 adds protected CAB fetch and a single-use write grant per package. T10 owns the protected reboot continuation and verification-only proof. [T09 regression scope](TEST-PLAN.md#t09-preparation)

### T10 and T11 recovery and audit

The native type 30 task keeps its temporary host and original boot MAC. Booting that MAC after a grant rotates the task proof into a verification-only mode. The FOS companion only scans installed versions in that mode, and Core refuses further policy, CAB, and grant requests. An installation that completes immediately can return the same readback on its original proof. Core compares versions for every granted device. Missing or pending evidence keeps the attempt recoverable, and a repeated terminal report can acknowledge only the already stored result.

The separately named recovery migration keeps previous grants recoverable for seven days from the last recorded grant or check-in, whichever historical timestamp is available. The old FOS companion cannot obtain a grant without a device ID. The new companion checks the server's recovery capability before requesting a write. Turning off new temporary updates still allows exact-MAC readback of an unresolved grant.

The scheduler serializes cleanup with grant issuance and readback. A granted write keeps its reservation until readback or its seven-day deadline, including after cancellation or an empty advisory report. It also occupies its firmware slot for that time, unless an administrator cancels the task: Cancel gives the slot back. At timeout the scheduler records outcome unknown before deleting the reservation. A task with no grant, in every mode, ends 24 hours after its last check-in. The native audit keeps the task, original site and actor, release and observed versions under `FOG_AUDIT_RETENTION_DAYS`. Operator release cannot remove an unresolved write.

### T06a upstream baseline

Core `working-1.9` was audited at `6f56bc707156b3314ae14141ba9086a30e36dbea`, including #3262 and #3200. FOS `master` was audited at `1768aa95330baf7377f1c53a4a95d26ddfd4175f`. Keep the native cache service and offline mode. For T08, agree on the protected metadata-only lookup and preserve type 29's read-only contract. For T09, enforce the current serving site's local firmware and model policy and require explicit release approval on both cached and fetched content. Keep task serving separate from administrative peer pulls. Start with the serving server unless equivalent session authorization for node delivery is approved. [Cache pull and offline mode](https://github.com/FOGProject/fogproject/pull/3262) · [CAB retry protection](https://github.com/FOGProject/fogproject/pull/3200)

The existing Core fixture suites passed on the audited upstream revision with PHP 8.2.36 and PHP CGI in Debian. The 20 suites reported 877 passing checks. [Suite breakdown](TEST-PLAN.md#t06a-baseline-results)

Reuse the published #3262 hardware results as baseline evidence for registered-host behavior. T06a evidence predates the T07 implementation and remains applicable to the native cache baseline. [Test plan](TEST-PLAN.md#hardware-qualification-after-approval)

### Previous documentation baseline

The pinned Core source and FOS reference were read and matched to the upstream audit. On maintainer merge `3e3bed171af78284bd23e89b2460e97fce148726`, GitHub's **Tests** workflow passed. Six jobs succeeded, including PHP 7.4 tests, upgrade from Stable, schema plan, and both schema database jobs. Five jobs were skipped (regenerate, PHPStan, upgrade rehearsal, vendor consistency, and release pins). The separate Auto-merge workflow was skipped. The maintainer also reported a passing pre-push check and PR-specific tests without a database. [Tests workflow](https://github.com/FOGProject/fogproject/actions/runs/50910926853) · [Auto-merge workflow](https://github.com/FOGProject/fogproject/actions/runs/50910925504) · [Maintainer report](https://github.com/FOGProject/fogproject/pull/3182#issuecomment-7928240307)

### T14 operator documentation and final review

Leave temporary maintenance disabled during normal upgrades. For a serving site that enables it, configure the site through the native server settings and give technicians only the permissions needed for their work. Inventory and availability are read-only. Availability uses the serving cache's signed metadata. Firmware Update requires separate authorization, an exact locally approved release, verified package content and the native model, power, maintenance-window and concurrency checks.

Temporary firmware tasks require HTTPS with a trusted server identity and a per-task boot proof. Use a matched FOS image that supports the server's write and readback protocol. Keep the approved CAB in the serving cache, especially for an offline profile. Report cache, transport or authorization failures through the native task flow.

Use the same PXE adapter after a capsule reboot so FOG can resume the original task. Keep the reservation until native verification or expiry resolves the attempt. The verification boot reads back the installed version and cannot request another write. After the temporary host is removed, review its result in the audit history under the existing retention setting.

Final integration review covers registered-host behavior, task scoping, cache and approval enforcement, the firmware device grid, and Remote FOG export and apply. The firmware grid continues to use the scoped server-side query. Remote export excludes temporary hosts. Remote manual apply reports a conflict when an incoming permanent host's MAC is reserved by a temporary host. [Maintainer revalidation of Remote FOG](https://github.com/FOGProject/fogproject/pull/3182#issuecomment-8036795505) · [Maintainer revalidation of the firmware grid](https://github.com/FOGProject/fogproject/pull/3182#issuecomment-8037689680)

The final Core review preserves maintainer merge `3c3bb90261542f71481c279170bd4d7b2dd8d7d3`, including temporary-host filtering in the new Overview grids. Its database regression checks that those views exclude a temporary host. The five physical read-only results and matched Core/FOS revisions are recorded in the [test plan](TEST-PLAN.md). The only open physical case is the T13 Capsule-on-Disk write and reboot. Core review can proceed while that hardware is unavailable. NVRAM support has a separate [FOS issue](https://github.com/FOGProject/fos/issues/318) and [design Draft](https://github.com/FOGProject/fos/pull/319). [Maintainer decision](https://github.com/FOGProject/fogproject/pull/3182#issuecomment-8052143122) · [Core merge CI](https://github.com/FOGProject/fogproject/actions/runs/51701091042)
