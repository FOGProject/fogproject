# FOG #3146 — Regression and hardware qualification plan

Use isolated synthetic hosts, sites, accounts, and firmware fixtures for automated tests. No production firmware, disks, host records, or imaging jobs are test fixtures.

## Automated regression matrix

| ID | Scenario | Required outcome |
| --- | --- | --- |
| R01 | Flags absent or disabled after fresh install and upgrade. Try normal boot and a direct firmware action for an unknown MAC. Toggle each switch alone. | No temporary host, task, boot grant, or report authorization unless the exact operation is enabled. Enabled inventory provides no write authority. |
| R02 | Registered known MAC runs types 29 and 30 with flags off/on, with permitted and denied accounts, global and model policy variants, and active or pending jobs. | Preserve task mode, eligibility, scope, task/approval behavior, state transitions, and active-task refusal. Existing registered reboot returns to the native task. |
| R03 | Authorized unknown MAC, pending MAC, placeholder SMBIOS, and duplicate SMBIOS with another MAC. Repeat with a duplicate out of scope and existing SMBIOS policy modes. | Eligible unknown MAC gets a marked temporary record. A duplicate warns and audits without assigning or changing the known host. Disclosure follows site scope. Pending or ambiguous MAC ownership is refused. |
| R04 | Scoping disabled, valid or invalid server site, same-site and different-site technicians, forged site claims, and a pending host. | With no sites in use, the task-type permission decides. With sites in use, only the one server-configured site and an in-scope technician are accepted. A pending host is refused in both cases. |
| R05 | Attempt imaging, multicast, groups, snapins, deployment policy, registration/replacement, host-type edit, agent actions, API, and bulk fan-out. | Only authorized temporary firmware operations reach the task engine. No normal assignment or implicit promotion. Ordinary registration succeeds once a reconciled session releases its MAC. |
| R06 | Inventory vs availability using signed metadata, unavailable metadata, malformed data, and a compatible offer. | Inventory is read-only. Availability records offers without requesting a CAB or staging. Unavailable metadata gives an explicit status. Neither operation grants update permission. |
| R07 | Approved, pending, excluded, revoked, wrong GUID/version/checksum and wrong-task CAB requests with global approval off/on, applicable local hardware model policies, a warm or manually pulled cache, and node delivery. | Explicit matching local approval is mandatory for each temporary write on every serving path. Exclusion wins. Preserve the applicable local model policy and revalidate before a new write, including after offer or download. Inventory credentials cannot fetch CABs. |
| R08 | Native ADR 0044 boot on HTTP and HTTPS, wrong MAC or attempt proof, older FOS, invalid report, and node fallback. | Boot proof belongs to one task and boot MAC. Preserve vendor metadata and CAB verification across both transports. A node without equivalent task authorization is ineligible. |
| R09 | Compatibility, vendor metadata/CAB verification, power, BitLocker/ESP or capsule restrictions, maintenance window boundaries and simultaneous write admission. | Use the native protections. Denials perform no write. A held task cannot grant a write. Updates compete under the same concurrency limit as registered firmware work, with equivalent protection across an unresolved lease. |
| R10 | Reboot after staging. Try the old token, a different MAC, and a valid fresh token for the same task and MAC. | The same host and task can verify readback. The fresh token is restricted to verification. A new write needs technician authorization. |
| R11 | Idle, canceled, and started sessions. Retry cleanup and exercise 24-hour and seven-day boundaries. | Work with no write grant expires 24 hours after its last check-in. An unreported write remains recoverable for seven days, then records outcome unknown before removal. Native audit survives and follows the existing retention setting. |
| R12 | Simultaneous same-MAC requests, repeated idempotency key with a different payload, native registration race, concurrent cleanup/new admission, failed host/task/audit commits. | One active temporary host/session and permitted task. Unrelated requests get a conflict. No partially admitted state or permanent host mutation. Native uniqueness arbitrates the registration race. |
| R13 | Finish, fail and abandon sessions, delete temporary hosts, reuse a MAC, and deliver repeated or conflicting completion reports. | Original site, actor, identity evidence, versions, approval, outcome and timestamps remain queryable. Tombstones reject stale authority. Identical completion is idempotent. Cleanup and foreign retention never remove the result. |
| R14 | Fresh and supported direct upgrade, repeated named migration, interrupted migration, fail-closed missing schema, and approved rollback drill with sessions drained. Run `tests/schema-named-file.test.php`, `tests/schema-named-self-guard-db.test.php`, and `tests/schema-local.sh`. | The loader discovers each ADR 0064 step from its dedicated file, respects dependencies, and records the step once. The existing `schema-named.php` stays unchanged. Existing hosts, firmware settings and logs are preserved. Flags are off. Rollback preserves history. |
| R15 | Independent site fixtures with offline mode enabled. Test a valid local generation with the peer unreachable, missing or invalid metadata and CABs, local approval differing from the peer, and node offers. | Valid local data supports authorized work. Unavailable or unverifiable data refuses writes. Offline mode suppresses vendor requests and storage-node offers. Readiness reports local availability and the serving site retains authority. |
| R16 | Online CAB failure followed by a repeat request, a different expected digest, recovery after the retry window, and a valid cached copy. Exercise metadata-only access before and after a native cache generation changes. | Reuse the native retry behavior. Cache publication and readiness leave task authorization intact. An authorized availability check fetches only metadata, and the same session cannot download a CAB. |

Extend `ipxe-firmware-menu-entries.test.php`, `bootmenu-firmware-task-reboot.test.php`, `firmware-endpoint*.test.php`, `firmware-cache*.test.php`, `firmware-approval.test.php`, `firmware-model-policy.test.php`, `firmware-hold.test.php`, `hostinfo-firmware-*.test.php`, `smbios-host-identity.test.php`, and scoped authorization/audit tests as applicable. Add real database cases for native MAC uniqueness and rollback, process-level concurrent requests with synchronized starts, and FOS script fixtures for read-only availability, write grants and capsule verification. Keep parallel tests independent with uniquely scoped fixtures. Prove a new regression test detects its target failure before relying on its passing result. Compare registered behavior with the pinned baseline through actual boot, queue, report and completion entry points.

### T09 preparation

- R07 policy coverage exercises the real decision reader with exact and mismatched GUIDs, versions, CAB names and digests, including case-insensitive database collation. It also checks exclusion on another GUID in the same release, exact CAB exclusion across releases, revocation between evaluations, inventory-only model policy, and unavailable policy reads.
- R09 hold coverage rechecks the native window boundary and cap for an already checked-in update. A queued or type 29 task cannot pass the write check. When a cap is configured, an unavailable count holds the grant.
- Integration coverage drives the real native iPXE, check-in, firmware report, and cache CGI endpoints on a scratch database. It exercises separate type 30 permission, default-off admission, boot transport, a warm offline CAB, wrong proof, MAC and version, approval revocation after fetch, a registered task occupying the shared cap, and denial of a repeated grant. The FOS fixture verifies that a refusal or a lost response invokes no firmware installer. The remaining cross-version, concurrent, and reboot cases stay in the broader matrix. Physical qualification remains T13.

### T10 and T11 recovery

- Boot the granted attempt again on the same MAC and on another MAC. Repeat the boot and try both earlier proofs. Check that the current proof can only report versions, even when new temporary updates are off. Try missing evidence, an identical replay, and a conflicting result.
- After a grant, let a checked-in device stay offline past the ordinary idle cutoff. Also end a granted task after an empty device report and sweep it past the ordinary ended-task cutoff. Both keep the original MAC and task for verification until the seven-day deadline. Check that a canceled attempt boots as usual, not into verification. Test the automatic release of an expired active attempt without operator cancellation. Run the sweep twice and force its first terminal audit to fail. Check rollback, retry, a single outcome-unknown event, and durable audit after removal.
- Boot the FOS verification mode with a firmware-tool double. Confirm one read-only scan and an authenticated report, including refusal of a failed report. Check that it does not fetch metadata or a CAB, install firmware, or use ordinary task checkout.

## T07 lifecycle coverage

The database regression in `tests/maintenance-host-db.test.php` covers the default-off migration, task permission, site configuration and scope, pre-existing regular and pending MACs, parallel reservations, blocked regular assignments, idle cleanup, and retained audit. The iPXE firmware-menu regression also exercises the refusal to route a temporary host through a registered-host firmware action. Task admission using ADR 0044 boot proof, availability reports, and later write and reboot qualification stay in T08–T13.

## T08 read-only coverage

The Core fixtures exercise opt-in and pending-host refusal, closed registration races for the primary MAC and for each writer of additional MACs, ordinary host visibility, scoped administrative release, admission and check-in, exact boot-MAC and proof matching, site changes, advisory inventory reports, metadata-only access with the cache offline, the 24-hour end of a task that never started or went silent, and the removal of ended hosts. `tests/maintenance-boot-db.test.php` drives the real boot menu, the FOS service endpoints, the REST lists, and the release form through PHP CGI. The FOS Inventory fixture checks how verified and unavailable metadata are reported and that the scan uses the native read-only device command. The registered firmware target and update fixture suites still run with synthetic devices and local doubles. [FOS companion tests](https://github.com/placix/fos/blob/dff00538e8fd831cc610059cbceb67a18fdbced7/tests/checks/firmware-inventory.sh)

## T06a baseline results

The following existing Core fixture suites ran on `6f56bc707156b3314ae14141ba9086a30e36dbea` under Debian with PHP 8.2.36 and PHP CGI. They reported 877 passing checks across 20 suites.

| Area | Suites (`.test.php`) | Checks passed |
| --- | --- | --- |
| Cache and delivery | `firmware-cache`, `firmware-cache-pull`, `firmware-cache-endpoint-cgi`, `firmware-cache-node-offer`, `hostinfo-firmware-cache-node` | 288 |
| Firmware authorization, reporting, and holds | `firmware-approval`, `firmware-model-policy`, `firmware-endpoint`, `firmware-endpoint-cgi`, `firmware-hold`, `hostinfo-firmware-approval` | 351 |
| Authorization and site scope | `authorization-failed-query`, `ipxe-menu-site-scope`, `site-scope`, `site-scope-lists`, `sitescope-failed-fetch`, `rest-reference-site-scope` | 147 |
| Task lifecycle | `bootmenu-firmware-task-reboot`, `ipxe-firmware-menu-entries`, `tasklog-records-cancel` | 91 |

These are native Core regression results. The FOS SHA identifies the audited source. The hardware evidence below identifies the FOS build actually booted for the earlier run.

## T12 comprehensive regression qualification

| Area | Evidence to collect |
| --- | --- |
| R01–R06 and R12 | Run the native maintenance host and boot database suites, iPXE menu and site-scope suites, and host site-scope API fixtures. Include parallel MAC reservations, native registration conflicts, permitted and denied task types, and unchanged registered assignments. |
| R07–R10, R15 and R16 | Run approval, model policy, holds, cache, pulls, node offers, and the real firmware and cache CGI endpoints. Run the four FOS firmware suites on the companion commit. Exercise an older FOS request without a device identifier, new FOS without the server recovery capability, and repeated readback with a rotated proof. |
| R11, R13 and R14 | Run lifecycle and retention fixtures and the named migration guard. Verify clean install, upgrade, and the PHP compatibility floor in the PR's CI matrix. Check that the normal audit retention policy applies after the host and task are removed. |

Record the exact Core and FOS commits and list passed and skipped CI jobs separately in Draft PR #3182. Carry the physical cases forward to T13.

## Hardware qualification after approval

The published #3262 hardware baseline covers native read-only inventory and a registered offline Secure Boot dbx update using a pulled cache. Temporary-host creation, scoped content access, ordinary firmware update and capsule continuation, audit, and cleanup remain part of #3146 qualification. [Published inventory result](https://github.com/FOGProject/fogproject/pull/3262#issuecomment-7963081945) · [Published offline dbx result](https://github.com/FOGProject/fogproject/pull/3262#issuecomment-7974530913)

1. Use the existing FOG-LAB PXE path. Stage the tested Core revision, apply its named migrations, and build or select the FOS kernel and init matching the tested companion revision. Record the artifact checksums and verify the lab's protected iPXE handoff before enabling any temporary operation. Record the original service settings and boot artifacts for restoration.
2. Verify the designated device and firmware SKU and versions, stable power, disk and ESP state, and the recovery method. Confirm the scheduled hardware window and that no unrelated jobs use the device. Run the firmware write using the native local release approval for the exact package.
3. Run read-only registered and unregistered inventory and availability on physical PXE. Correlate menu, login, task and audit records. Check a denied cross-site or disabled action using synthetic identities. Exercise duplicate SMBIOS with controlled credentials and NICs on the read-only paths.
4. With update enabled on the protected path, exercise an unapproved offer, then the approved supported release on the designated device. Capture compatibility, power, window, concurrency, and content decisions. For a supported capsule, verify pre- and post-reboot versions, Secure Boot continuity where applicable, the same temporary host and task on the next PXE boot, and exactly one staging. Record the absence of a second write and of any deployment task. A device or release without a supported capsule leaves that hardware case pending.
5. Use synthetic faults or a dry run for interruption and reboot-loss cases. Check abandoned read-only cleanup, durable outcomes after removal, and a registered-host smoke test. Restore the original boot artifacts and settings after the run. Keep retained audit evidence.
6. For each run log the actual Core SHA, schema state, FOS source SHA and build ID, boot artifact checksums, site role, authorized operation, case ID, outcome, timestamps, and evidence location. Publish reduced results without lab identifiers. Use passed, failed, blocked, or not run, and include the reason and any limits in model or architecture coverage.

### T13 physical results and remaining cases

| Case | Status | Evidence or next run |
| --- | --- | --- |
| Temporary Host – Firmware Inventory | Passed on ThinkPad T580 | On December 24, 2026, the protected PXE flow associated the boot MAC with a temporary host in the candidate database. FOG accepted the report at 01:31 UTC with seven firmware components and completed native task 6 at 01:32 UTC. The native administrative action released the MAC and removed the temporary host after capturing the report. Release audit persisted and the permanent host identity and assignment snapshot matched the pre-run snapshot. Firmware updates were off. Reuse this result for the temporary inventory lifecycle. |
| Registered Host – Firmware Inventory | Passed on ThinkPad T580 | The existing host owned the completed task and its seven-component report. There was no temporary reservation. Permanent registration and assignments were unchanged. |
| Firmware Availability – Cache Ready | Passed on ThinkPad T580 | FOS verified the signed offline metadata and reported seven components and zero offers. The temporary host and reservation were released after completion. The report and audit were retained. |
| Firmware Availability – Cache Not Ready | Passed on ThinkPad T580 | FOS reported `metadata-unavailable` in the separate offline profile, with seven components and zero offers. The temporary host and reservation were released. The report and audit were retained. |
| SMBIOS Duplicate Detection | Passed on ThinkPad T580 | An alternate USB Ethernet adapter produced a separate temporary host and the expected duplicate warning and audit event. The task completed, the reservation was released, and the permanent reference host and its assignments were unchanged. |
| Approval, write, and reboot verification | Sole open T13 case. Suitable Capsule-on-Disk hardware unavailable. | Native fwupd diagnostics on the ThinkPad P53 and Lenovo M70q Gen 3 confirmed applicable BIOS upgrades after explicit ESP detection. Both devices selected the NVRAM method and lacked the Capsule-on-Disk capability required by the current FOS build. No available device was shown to support Capsule-on-Disk and offer an applicable update. When such a device is available, approve the exact package, stage once, resume the same task over PXE, and verify the installed version, Secure Boot, audit, and native reservation release. |
| Interrupted and abandoned maintenance | Covered by T12 automation | T12 covers the recovery cutoff, retained audit and scheduler retries. Synthetic fault injection covers interruption after a write grant. |

The physical read-only run used Core `7526a2c5192156e3c538771ce51d39e280ad54e0`, FOS `49eac40f35df172c54cf55bb16b5a57b2ab17516` over the FOS base `1768aa95330baf7377f1c53a4a95d26ddfd4175f`, and isolated LAB boot configuration. It used a LAB workaround for empty rows in the administrative release checks. The upstream follow-up fixes result handling in the database wrapper and tests the native release form.

The four remaining read-only profiles completed on Core `896038233c43006db0c8d1d28fe2dbad9d8b736f` and the same FOS boot pair. The ready and not-ready cases used separate offline caches. Reuse these physical results when checking later Core merges. Repeat a physical case only when a change affects its tested behavior.

Prepare the separate write and reboot case after identifying a supported device and an exact locally approved release. The `3146` submenu serves read-only cases with firmware writes disabled. NVRAM delivery is tracked independently in [FOS #318](https://github.com/FOGProject/fos/issues/318). The maintainer agreed that the single open Capsule-on-Disk hardware test does not hold up Core review. [Maintainer decision](https://github.com/FOGProject/fogproject/pull/3182#issuecomment-8052143122)

Coordinate only the test device, candidate settings, and any cache or serving node that the run will modify. Keep unrelated PXE entries and isolated candidates available. The read-only T580 task has released its reservation, so the device is available for other tests. Book it again only if selected for a remaining case.

[Architecture](ARCHITECTURE.md) · [Implementation plan](IMPLEMENTATION-PLAN.md)
