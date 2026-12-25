# Task tracker

| Task | Status | Owner and acceptance | ADR 0066 integration |
|---|---|---|---|
| T01 Upstream audit | Complete | Source and maintainer audit in Architecture. | |
| T02 Architecture | Approved | #3187 records the review and decisions. | |
| T03 Verified reconstruction | Merged in A–C | A records metadata and the source. B integrates the native worker and verifies the generation manifest before Ready. C gates native unicast on the verified source and pinned root. | `RouteTasking` owns API task admission. `ImageVerify` owns preparation. |
| T04 Lifecycle | Merged for unicast and multicast | A guards open sources. B reconciles terminal owners, signals canceled children and sweeps terminal trees. C and D connect the native task and session lifecycle. | `RouteTasking` owns task cancel, `RouteImages` owns generation deletion, and `RouteEntityDelete` owns whole-image and storage-node deletion. |
| T05 Unicast | Merged in C | Immediate single-host API, single-host Web and host-list bulk Web admission use the native NFS and HTTPS delivery paths. Physical transport evidence is tracked in T14. | `RouteTasking` validates the host-only API generation. Native boot, check-in and HTTPS content handlers gate delivery. |
| T06 Multicast | Merged in #3407 | Review and CI passed on `c3e69f8886`. LAB-MCAST-2 follows on a Beta containing the merge, with both physical targets verified against their recorded releases. | `RouteTasking` covers API start and cancel. Native session services own sender and join logic. |
| T07 Web UI | Unicast and multicast merged | Single-host, bulk and multicast selectors default to Current. | `RouteImages` owns the API generation catalog. Native Web forms own selection. |
| T08 PXE | Merged in #3555 | Both native entries use the opt-in selector and existing authorization, native preparation and fail-closed boot. Both physical PXE runs remain open on Beta. | `RouteImages` retains PIN management. The native PXE handlers own both deploy entries. |
| T09 History and audit | Ready for review in #3563 | Task History and the native audit trail retain the source and generation from the successful check-in and checkout. Existing rows without an observed source remain readable. | Native `TaskLog` and `Audit` writers. Archive bindings on active tasks remain internal. |
| T10 Qualification | Automated checks and unicast LAB passed | T19 tracks the physical multicast and PXE cases on the Beta line after merge. | Guard regressions cover the delivery handlers and dispatch to `RouteTasking`, `RouteImages` and `RouteEntityDelete`. |
| T11 PR A handoff | Complete | Maintainer approved `4c53670201`. Upstream merged it as `36eb5cf90a`. Nested plugin deletes remain a nonblocking follow-up. | Existing core image and node delete guards are covered. |
| T12 PR B qualification | Complete | B was synchronized with `working-1.9` after A merged. The B-only diff passed local tests and applicable CI. The maintainer approved and merged #3325 after the review handoff. | Native worker, integrity, cancellation, reconciliation, signed node reports and cleanup. |
| T13 Web Unicast delivery | Merged in C | #3332 includes immediate single-host and host-list bulk Web Unicast. #3408 completes the three #3402 follow-ups. | Host-list bulk applies site selection per host and rolls back the entire selection on admission failure. T14 tracks physical delivery. |
| T14 Unicast delivery LAB | Passed | Current and archived images passed physical NFS and HTTPS runs on Core `c46cf01ee1`, FOS `20261222-174005`. Current files retained their checksums. | Server-side tests on `c7ac68eca1` covered cancellation, a damaged generation, low space, active holds and orphan reconciliation. T19 tracks the physical multicast and PXE runs. |
| T15 Tracker | Complete for this update | Current PR heads, prerequisites and qualification evidence are recorded below. | #3187 remains the architecture and tracking draft. |

## Maintainer findings

The numbers match the original review. The references below record the implementation and evidence for each finding. The guard IDs link to the [test matrix](TEST-PLAN.md#guard-matrix).

| Finding | PR | Acceptance criterion | Tests |
|---|---|---|---|
| 1 Deploy tree | B | Use the sibling deploy namespace and atomically publish on the same filesystem. Restore sweep leaves active deploy trees intact. | G05, G08, G10 |
| 2 Existing hold | A | Acquire an open source and extend manual delete, retention and keep-list guards in their SQL statements. | G03, G04, G05. Local red/green and concurrent delete passed on A. |
| 3 Worker | B | FOGImageVerify serializes deploy-prepare and prioritizes it over queued ingest and sweep. | G08, G09 |
| 4 Space | B | Existing room check accounts for Ready trees. Low space or write error refuses and cleans up. | G09, LAB-SPACE |
| 5 Preparing boot | C, E | Timed retry at boot and a refusal at check-in before Ready. | G06, LAB-PXE-LOGIN, LAB-PXE-PIN |
| 6 Cancel | B | Cancel signals a rebuilding child, cleans the tree and releases the hold. | G10, LAB-CANCEL |
| 7 Storage resolver | B, C, D | Resolve and pin the approved root, then fail closed on changed placement at each handoff. | G06, G07 |
| 8 Site multicast | D | Session admission requires the generation on the actual sending node. | G07, LAB-MCAST-2 |
| 9 Terminal teardown | B, C, D | Terminal task or session triggers teardown. Sweep handles terminal or missing owners. | G05, G10 |
| 10 PR boundaries | A–F | One draft per slice with explicit prerequisites, independent evidence and Current as default. | PR scope and baseline comparison |
| 11 Guard tests | A–F | Exercise guards with authorized/denied requests, concurrent operations, faults and edge inputs. Record red and green evidence. | G01–G11 |
| 12 Delivery LAB | C, D, E | Record the named runs and corresponding maintainer evidence when available. | LAB-NFS, LAB-HTTPS, LAB-MCAST-2, LAB-PXE-LOGIN, LAB-PXE-PIN, LAB-CANCEL, LAB-SPACE |

## PRs and evidence

[Architecture reference #3187](https://github.com/FOGProject/fogproject/pull/3187) · [Maintainer review](https://github.com/FOGProject/fogproject/pull/3187#issuecomment-7929889420) · [Approval](https://github.com/FOGProject/fogproject/pull/3187#issuecomment-7929960106)

| PR | Reference | Status |
|---|---|---|
| A | [Merged #3320](https://github.com/FOGProject/fogproject/pull/3320) | Maintainer-approved head `4c53670201c0f99c443e33a33d22695a5e8042aa` merged into `working-1.9` as `36eb5cf90ac3c2e0c104e04e0f9cfa8562b0235f`. |
| B | [Merged #3325](https://github.com/FOGProject/fogproject/pull/3325) | Qualified and approved head `2d16816d644222e3270c9eda137ae964e4d24a15` merged into `working-1.9` as `78e548c3ab420da59a991bb58b8f47b72673cf15`. |
| C | [Merged #3332](https://github.com/FOGProject/fogproject/pull/3332) | Native web unicast merged as `4c69ecc954`. [#3402](https://github.com/FOGProject/fogproject/issues/3402) closed after [#3408](https://github.com/FOGProject/fogproject/pull/3408) merged. |
| D | [Merged #3407](https://github.com/FOGProject/fogproject/pull/3407) | Tom approved `c3e69f8886`. The merge is `810a73300f` and its upstream CI passed. LAB-MCAST-2 follows on the Beta line. [Approval](https://github.com/FOGProject/fogproject/pull/3407#pullrequestreview-6485413704) · [Merge CI](https://github.com/FOGProject/fogproject/actions/runs/51416791663) |
| E | [Merged #3555](https://github.com/FOGProject/fogproject/pull/3555) | Head `939fc846d2` passed CI and moved to Ready for review with Auto-merge off. The maintainer merged it as `b1f554e7b3`. |
| F | [Ready for review #3563](https://github.com/FOGProject/fogproject/pull/3563) | Head `61b5d3a3a7` includes the maintainer's changes and merges cleanly with `working-1.9` at `706a7e362b`. C #3332, D #3407 and E #3555 are merged. F uses their shared native task lifecycle and remains independently reviewable. Auto-merge is off. |

#3408 uses the archive's recorded architecture when available, defers task-cancel events and U-Boot file removal until commit, and surfaces unusable storage paths as a deployment refusal. Its PR records the database regression tests and both PHPStan passes.

Phase E was aligned after #3407 merged. It reused native unicast preparation and the existing Ready checks, and retained the shared boot and hostless task code. [Maintainer review and handoff](https://github.com/FOGProject/fogproject/pull/3407#issuecomment-7985075621)

The LAB-MCAST-2 run checks two physical clients against Current and one archived generation on a Beta containing the merge of #3407. Record the actual sender and a single verified tree. Verify that the source and hold survive sender exit until the final client completes, then verify cleanup and the unchanged Current checksums. The existing read-only FOS inventory precedes the write run. Match each target to its recorded release. [Maintainer approval](https://github.com/FOGProject/fogproject/pull/3407#pullrequestreview-6485413704)

| Follow-up | Status and evidence |
|---|---|
| T16 Upstream alignment | Complete. E builds on `810a73300f`, preserves the merged D behavior and includes maintainer commits `d59a73fa7e` and `939fc846d2`. |
| T17 PXE selection | Implemented. Default-off `FOG_PXE_ARCHIVE_DEPLOY`, Current default, authorized login and PIN paths, registered and hostless admission, native worker and historical settings. |
| T18 PXE review and CI | #3555 passed all ten executed jobs on `939fc846d2`, including 1,486 PHP 7.4 test files, PHPStan, schema planning, both upgrade paths and the three database legs. Regeneration, vendor lock comparison, release-pin resolution and Auto-merge were skipped. The PR subsequently merged. [Tests](https://github.com/FOGProject/fogproject/actions/runs/51423231608) · [Auto-merge](https://github.com/FOGProject/fogproject/actions/runs/51423230973) |
| T19 Shared Beta and LAB | Common candidate `1.9.0-beta.1610` (`706a7e362b`) contains D and E. At the last check, the master reported `1.9.0-beta.1543` and retained the existing read-only PXE probe. The separate lab node was unreachable. The shared upgrade, LAB-MCAST-2 and both native PXE runs remain open after merge. [Beta candidate CI](https://github.com/FOGProject/fogproject/actions/runs/51432258066) |
| T20 Phase F | #3563 is Ready for review. The 23-check database suite passed and reported seven expected failures on the unchanged code. The maintainer preserved the native activity sentence, translated the history detail and corrected the hostless fixture. GitHub passed all ten executed jobs on `61b5d3a3a7`, including 1,494 PHP 7.4 test files, PHPStan, both schema upgrades and all three database legs. Regeneration, vendor lock comparison, release-pin resolution and Auto-merge were skipped. [Review](https://github.com/FOGProject/fogproject/pull/3563#issuecomment-8008363310) · [Tests](https://github.com/FOGProject/fogproject/actions/runs/51435131413) · [Auto-merge](https://github.com/FOGProject/fogproject/actions/runs/51435130694) |

The hostless integration tests cover the MAC-bound token, a timed retry on the same Preparing task, the verified FOS boot line when Ready, the boot-time disk, manifest refusal and rollback on a source write fault. The PIN test checks that the archive form submits to the main server even when a location hook changed the boot URL.

The maintainer review confirmed the native login, menu password, site and PIN checks. Its fixes use a MAC from the filtered list, cancel the earlier queued archive on a fresh selection, carry shutdown and debug options, honor pending-host shutdown, use the native hostless FOS arguments and render the setting as a checkbox. Both physical PXE runs remain open for the Beta line. [Maintainer review](https://github.com/FOGProject/fogproject/pull/3555#issuecomment-8006541022)

Local qualification on `939fc846d2` passed 726 focused assertions and both node boundary suites. The fixtures covered the archive worker and sources, boot menu, PIN, site scope, and named schema. Both PHPStan configurations and prepush passed.

The Phase F review head `61b5d3a3a7` passed targeted activity-viewer, hostless, multicast rejoin and API contract tests and prepush. An isolated merge with upstream `706a7e362b` passed 679 checks covering native history, archived unicast and multicast, PXE, the activity viewer and hostless tasking. The user documentation follow-up covers Task Management history details, the Image Archive cross-link and the `task.deploy.source` audit event. [Documentation scope in #3563](https://github.com/FOGProject/fogproject/pull/3563)

## User documentation and ownership

- Tom Elliott's merged user docs cover [Web unicast and archive selection](https://github.com/FOGProject/fog-docs/pull/784), [archived multicast](https://github.com/FOGProject/fog-docs/pull/802), and [PXE selection and the default-off setting](https://github.com/FOGProject/fog-docs/pull/819). Tom took responsibility for multicast UI screenshots. [Multicast handoff](https://github.com/FOGProject/fogproject/pull/3407#issuecomment-7985075621)
- The Phase F user docs owner is to be confirmed in the Phase F handoff. The outstanding material is the completed deploy's generation in Task Management, the Image Archive cross-link, and the `task.deploy.source` event in the audit log. Cover Current, archive generation 0 and older rows with an unspecified source. [Phase F docs scope](https://github.com/FOGProject/fogproject/pull/3563)
- `placix` tracks LAB-MCAST-2 and both native PXE cases under T19. Run these on the Beta line after merge. [Maintainer qualification policy](https://github.com/FOGProject/fogproject/pull/3407#pullrequestreview-6485413704)

## Nonblocking engineering follow-ups

- Review the scope of archive protection for nested plugin-driven image and storage-node deletes.
- Review the existing HTTP 500 response to a delete deadlock.

The Phase A approval records both as deferred. [Maintainer approval](https://github.com/FOGProject/fogproject/pull/3320#pullrequestreview-6458800786)

## Historical qualification evidence

The earlier [ADR 0066 documentation run](https://github.com/FOGProject/fogproject/actions/runs/50917773868) passed the PHP 7.4 documentation subset. PHPStan and schema, database and upgrade execution were skipped. Earlier local router and schema baselines remain in the project history.

The [approved architecture documentation run](https://github.com/FOGProject/fogproject/actions/runs/50924378322) passed the documentation subset. PHPStan and database execution were skipped.

For A, the hold and snapshot assertions failed on unmodified `52df24393d` with equivalent disposable fixtures and passed on the candidate. The concurrent delete case uses two database connections. The [first CI run](https://github.com/FOGProject/fogproject/actions/runs/51012464911) showed that the historical upgrade fixture needed to expect one additional declared and present foreign key. Commit `50023a441c` corrected that expectation. The [next run](https://github.com/FOGProject/fogproject/actions/runs/51013302127) passed the upgrade rehearsal and exposed a separate database fixture that assembled the archive schema without applying the named migration. Commit `2d83843a13` fixed the fixture by applying the production named step. All 110 assertions in the corrected fixture passed locally.

The [CI run for A head `2d83843a13`](https://github.com/FOGProject/fogproject/actions/runs/51014748417) completed successfully.

- Passed — change detection, PHPStan, schema plan, upgrade rehearsal, upgrade from stable, PHP 7.4 tests, the individual MariaDB 10.5, MariaDB 11.8 and MySQL 8.0.13 jobs, and the schema-leg summary.
- Skipped — regenerate, release pin resolution, Composer vendor lock comparison and the separate [auto-merge workflow](https://github.com/FOGProject/fogproject/actions/runs/51014747416).

No delivery LAB run applies to A.

Maintainer commits `d24faa5d7d` and `f97785450f` keep an archive with NULL settings when the snapshot read throws and record one fault line with the image, generation and error. The same handoff test failed two assertions on the prior public head and passed all 32 on the reviewed head. The hold test passed 14 including the legacy settings fallback. The named schema file, FK map, optional-column defaults, capture verification, ingest, integrity fixture and named-step self-guard checks also passed. [Review](https://github.com/FOGProject/fogproject/pull/3320#issuecomment-7945608870) · [Logging follow-up](https://github.com/FOGProject/fogproject/pull/3320#issuecomment-7945674540)

- Passed on `f97785450f` — change detection, PHPStan, schema plan, PHP 7.4, three database variants, both upgrade jobs and the schema-leg summary. [GitHub CI](https://github.com/FOGProject/fogproject/actions/runs/51024336622)
- Skipped — regenerate, release pin resolution, Composer vendor lock comparison and [auto-merge](https://github.com/FOGProject/fogproject/actions/runs/51024336157).
- The HTTP 409 guard and Recently Deleted follow-up at `a3ce13a97e` passed 17 local hold assertions and 60 route and recycle-bin assertions. The tests verify that the delete names the owner, leaves the task active, queues no files and restores archive rows without reviving a source. [Maintainer decision](https://github.com/FOGProject/fogproject/pull/3187#issuecomment-7945630408) · [CI for the follow-up](https://github.com/FOGProject/fogproject/actions/runs/51034651142)
- The follow-up CI found that PDO on PHP 7.4 did not report transactions opened through SQL. Commit `ee8d23f697` uses FOG's transaction depth as well as native PDO tracking. Commit `2e383a2061` separates a failed Restore read from the case where the guard itself cannot read the archive table. The first case returns 500 and rolls back the Restore request and its new image. The second refuses the parent delete and leaves files and rows in place. The affected local Restore, recycle-bin, webhook and archive hold tests passed. [CI for the corrected A head](https://github.com/FOGProject/fogproject/actions/runs/51036581983)
- Maintainer commit `d47d40a77c` exercises both image-page delete paths with file removal selected and tests the name of a multicast session in the HTTP 409. Its local run passed 65 recycle-bin and delete checks, 17 hold checks and 142 Restore checks. [Maintainer review](https://github.com/FOGProject/fogproject/pull/3320#issuecomment-7947603256) · [CI for the current A head](https://github.com/FOGProject/fogproject/actions/runs/51036842246)
- A at `d47d40a77c` passed — change detection, PHPStan, schema plan, PHP 7.4, both upgrade jobs, MariaDB 10.5, MariaDB 11.8, MySQL 8.0.13 and the schema-leg summary.
- A at `d47d40a77c` skipped — regenerate, release pin resolution, Composer vendor lock comparison and [auto-merge](https://github.com/FOGProject/fogproject/actions/runs/51036839468).

For B, the unchanged A base failed four assertions for signed result handling and the new Ready and reconciliation contract. The candidate passed 88 assertions in the signed-report and worker fixture, 15 in the native build and cancellation fixture, and 112 in the chunk-index suite. The worker fixture verified manifest selection, Ready and orphan cleanup dispatch. Existing local archive ingest, Restore and node-report Restore tests passed. [B-only changes](https://github.com/placix/fogproject/compare/2e383a20617c86d16bcebd1b93e24291bd1b1bce...127d82deb92d1395703d6c43de2019ba6b6cfae4) · [B CI](https://github.com/FOGProject/fogproject/actions/runs/51036670047)

- B at `127d82deb9` passed — change detection, PHPStan, schema plan, PHP 7.4, both upgrade jobs, MariaDB 10.5, MariaDB 11.8, MySQL 8.0.13 and the schema-leg summary.
- B at `127d82deb9` skipped — regenerate, release pin resolution, Composer vendor lock comparison and [auto-merge](https://github.com/FOGProject/fogproject/actions/runs/51036669480).

## Review handoff and PR C preparation

- A at `61cd38c45a` passed 19 local archive hold and settings checks and 32 capture handoff checks. Format 0 is Partclone Gzip and now stays 0; unset values are stored as JSON null. [Maintainer change](https://github.com/FOGProject/fogproject/pull/3320#issuecomment-7948274486) · [Current A CI](https://github.com/FOGProject/fogproject/actions/runs/51041324379)
- A passed change detection, PHPStan, schema planning, PHP 7.4, both upgrade jobs, MariaDB 10.5, MariaDB 11.8, MySQL 8.0.13 and the schema-leg summary. Regenerate, release pin resolution and Composer vendor lock comparison were skipped. A is Ready for review. GitHub skipped the Auto-merge workflow for the status change. [Handoff](https://github.com/FOGProject/fogproject/pull/3320#issuecomment-7948632282) · [Auto-merge](https://github.com/FOGProject/fogproject/actions/runs/51043656986)
- The maintainer briefly enabled Auto-merge after the handoff and disabled it again at 11:26 UTC. GitHub confirmed that A remained Ready for review and Auto-merge was disabled on both A and B. [Follow-up](https://github.com/FOGProject/fogproject/pull/3320#issuecomment-7948632282)
- B at `3d01bda687` passed all ten executed CI jobs. Regenerate, release pin resolution, Composer vendor lock comparison and Auto-merge were skipped. [Maintainer review](https://github.com/FOGProject/fogproject/pull/3325#issuecomment-7948017435) · [CI at `3d01bda687`](https://github.com/FOGProject/fogproject/actions/runs/51039599377) · [Auto-merge](https://github.com/FOGProject/fogproject/actions/runs/51039598865)
- Carry the reviewed A/B settings contract into C. B at `2c887190c7` passes every stored integer through, including format 0 and compression -1. JSON null uses the native default. Local worker and native rebuild tests passed 91 and 15 checks. All ten executed GitHub jobs passed. Regenerate, release pin resolution, Composer vendor lock comparison and Auto-merge were skipped. [B settings follow-up](https://github.com/FOGProject/fogproject/pull/3325#issuecomment-7948491717) · [B CI](https://github.com/FOGProject/fogproject/actions/runs/51042818412)
- A at `4c53670201` applied site-aware visibility to the conflict message. All 74 local recycle-bin and delete checks and the GitHub CI run passed. The nested-delete follow-up was deferred at approval. [Site visibility](https://github.com/FOGProject/fogproject/pull/3320#issuecomment-7948672863) · [A follow-up CI](https://github.com/FOGProject/fogproject/actions/runs/51043991183)
- C qualified native Web task admission, boot and check-in, and existing NFS and HTTPS delivery. The LAB-NFS and LAB-HTTPS runs included one Current control per transport, archive payload identification and Current integrity checks. [LAB evidence](TEST-PLAN.md#completed-lab-evidence)

## T11–T15 qualification

- A was approved on `4c53670201` and merged into `working-1.9`. Nested plugin deletes are a nonblocking follow-up. The existing HTTP 500 response to a deadlock is also nonblocking. [Maintainer approval](https://github.com/FOGProject/fogproject/pull/3320#pullrequestreview-6458800786)
- B incorporates the maintainer's Preparing-only worker selection and settings sentinel fixes. After the A merge, the B diff against `working-1.9` contains 15 B files. Eleven local test suites passed, covering rebuild and integrity, holds, cancellation, reconciliation, cleanup, signed reports and existing archive ingest and Restore behavior. [B-only changes](https://github.com/placix/fogproject/compare/bbe7219123402049cad760176d65ed449d1489f5...2d16816d644222e3270c9eda137ae964e4d24a15)
- The operator authorized Ready for review on the qualified B head. GitHub confirmed the status change with Auto-merge disabled. The maintainer approved the same head and merged B into `working-1.9`. [B approval](https://github.com/FOGProject/fogproject/pull/3325#pullrequestreview-6459293729)
- B CI passed change detection, PHPStan, upgrade from stable, PHP 7.4 tests, upgrade rehearsal, schema plan, MariaDB 10.5 and the aggregate schema gate. [B CI](https://github.com/FOGProject/fogproject/actions/runs/51048394885)
- B CI skipped regenerate, release pin resolution and vendor lock comparison. The MariaDB 11.8 and MySQL 8.0.13 legs did not run for the B-only diff. Auto-merge was skipped. [B CI](https://github.com/FOGProject/fogproject/actions/runs/51048394885) · [Auto-merge](https://github.com/FOGProject/fogproject/actions/runs/51048394317)
- C was initially stacked on B. C uses the installed send configuration for the resolved archive pool and keeps the archive binding internal. The current comparison starts at the merged upstream revision. [C-only changes](https://github.com/placix/fogproject/compare/b2235c6157580f42a77eb9013dc60509ec28c302...2d344649716a5222c05cc1e1be2e89749f472fe1)
- The maintainer's `bbcbfa78c0` fix applies the native `osid=0` when the archive snapshot contains a null OS. On the synchronized head, the archived source and kernel regression passes 13 checks. The unversioned and v1 OpenAPI walks passed 39 and 45 local checks. The API v2 naming check passed 1,705 checks and confirms the binding is hidden. Prepush, content sender and content endpoint checks passed locally. [C review](https://github.com/FOGProject/fogproject/pull/3332#issuecomment-7950420843)
- Earlier C runs exposed a missing classmap entry and API contract fixture regressions. The synchronized branch corrects those cases. [Previous API fixture run](https://github.com/FOGProject/fogproject/actions/runs/51053226856)
- C's four physical delivery runs and server-side guard evidence are recorded with their tested revisions. [LAB evidence](TEST-PLAN.md#completed-lab-evidence)

## PR C review follow-up

| Task | Status | Evidence |
|---|---|---|
| U1 Synchronize | Complete | `4359403710` merges `ab3461e692` and upstream `eb6ebf9b39`. It retains the full maintainer history, including `bbcbfa78c0` and its kernel regression. |
| U2 Guard regression tests | Complete locally | Both isolated DB suites passed on `99d1367eb1`, with 34 checks in the C suite and 35 in the maintainer suite. They cover archived HTTPS, generation parsing, node eligibility, Preparing at check-in, token rotation, manifest confinement and separation from Current. |
| U3 Host-info and HTTP behavior | Complete locally | Post-download metadata uses the pinned archived path and historical OS. An absent manifest file returns HTTP 404. Missing Ready state and a file outside the archive source still refuse delivery. |
| U4 Site-aware node selection | Implemented and tested | An eligible host-location node holding the generation is preferred. The native fallback chooses an eligible holder in the image group. The pinned node wins at boot. At zero client slots new admission is refused and an active HTTPS task continues with its existing token. |
| U5 Automated qualification | Complete | The synchronized head passed local prepush, both PHPStan configurations, the OpenAPI walks and the targeted regressions, including 34 source and 45 maintainer guard checks. All executed GitHub CI jobs passed. |
| U6 Tracker and review draft | Complete | The review handoff kept #3332 in draft with Auto-merge disabled. U7 and U8 track the follow-up admission paths. |
| U7 API task creation | Implemented | `b76842e02a` adds an optional integer `generation` to immediate single-host Unicast. Omitted generation uses Current. Tests cover generation zero, invalid inputs, access, source binding, cancellation and protection from generic writes. Follow-up `914b8d894a` preserves the frozen OpenAPI schema reference. |
| U8 Bulk Web Unicast | Implemented | `111ea20b48` adds archive selection to the host-list action for hosts sharing an assigned image. Each host uses its own native placement. A stale selection or unavailable generation rejects the whole batch. The maintainer follow-up `eecaf82976` names the refusing host and propagates server errors as HTTP 500. |
| U9 Automated qualification | Complete | The PHP 7.4 job on `111ea20b48` caught a frozen OpenAPI schema reference change. Follow-up `914b8d894a` preserves the old reference. The maintainer head passed all executed GitHub checks. |
| Bulk form qualification | Complete | All 16 local checks on `2d34464971` exercise real URL-encoded POSTs through the management dispatcher. Pending host and stale image return 400, an image denied by scope returns 403, and a task write fault returns 500 after a complete rollback. Archive and Current controls return 201. The form suite passed on all three CI database legs. |

- The new missing-file check failed with the earlier HTTPS endpoint and the complete 34-check suite passed with the correction. The maintainer added a second guard suite on `99d1367eb1`. [Maintainer follow-up](https://github.com/FOGProject/fogproject/pull/3332#issuecomment-7951266444)
- Tom's approved site-node rule and the admission-only client-slot check are implemented. The merge retains upstream WIM task validation for Current tasks and the upstream Current image-folder confinement. Archived files keep their stricter pinned canonical path check. [Site-node implementation](https://github.com/FOGProject/fogproject/pull/3332#issuecomment-7952019982) · [Admission fix](https://github.com/FOGProject/fogproject/pull/3332#issuecomment-7952489469)
- The previous CI run was superseded by the maintainer's branch update. All 11 executed jobs passed on `99d1367eb1`, including PHPStan, PHP 7.4, both upgrade jobs and the MariaDB 10.5, MariaDB 11.8 and MySQL 8.0.13 legs. Regenerate, release pin resolution and the separate Auto-merge workflow were skipped. [Current CI](https://github.com/FOGProject/fogproject/actions/runs/51060098913) · [Auto-merge](https://github.com/FOGProject/fogproject/actions/runs/51060097826)
- On `4359403710`, all 11 executed jobs passed, including PHPStan, PHP 7.4, both upgrade jobs and the three database legs. Regenerate, release pin resolution and the separate Auto-merge workflow were skipped. The earlier node-selection code failed four site and boot checks. The old slot guard failed both running-transfer checks. [Merge-head CI](https://github.com/FOGProject/fogproject/actions/runs/51103235984) · [Auto-merge](https://github.com/FOGProject/fogproject/actions/runs/51103235318)
- Upstream moved to `72f51cb197` during CI. A merge-tree check found no conflict. The published qualification refers to the synchronized and tested base `eb6ebf9b39`.
- U7 and U8 passed 183 API checks, 115 OpenAPI document checks, 15,808 route contract checks, the three OpenAPI walks, 49 archive guard checks and 34 source checks. The earlier task route failed four new API checks. Removing the bulk transaction in an isolated copy failed the rollback check after the first native placement. [C-only changes](https://github.com/placix/fogproject/compare/b2235c6157580f42a77eb9013dc60509ec28c302...111ea20b485c833a41b66a860503d57a090ac78a)
- On `111ea20b48`, 10 jobs passed, including PHPStan, both upgrades and all three database legs. PHP 7.4 failed on the unversioned schema reference. Regenerate, release pin resolution and the separate Auto-merge workflow were skipped. The existing frozen-contract test and fixture are unchanged. [GitHub CI](https://github.com/FOGProject/fogproject/actions/runs/51112834176) · [Auto-merge](https://github.com/FOGProject/fogproject/actions/runs/51112832443)
- The maintainer head superseded the CI run for `914b8d894a`. The follow-up tests cover string generations on all three API versions and bulk rollback when a selected host already has an active imaging task. The CGI form qualification now exercises the pending-host, stale-image and image-scope cases. [Maintainer review](https://github.com/FOGProject/fogproject/pull/3332#issuecomment-7959708692) · [Maintainer-head CI](https://github.com/FOGProject/fogproject/actions/runs/51115917489)
- Upstream moved to `2ea2834863` during qualification. A conflict-free temporary merge with `eecaf82976` passed 309 API checks, 50 archive guard checks, 34 source checks, all targeted OpenAPI suites and both PHPStan configurations. The published head still uses `b2235c6157` as its merge base.
- Passed on `eecaf82976` — 11 jobs, including PHP 7.4, PHPStan, vendor verification, both upgrades, schema plan, MariaDB 10.5, MariaDB 11.8, MySQL 8.0.13 and the database summary. [GitHub CI](https://github.com/FOGProject/fogproject/actions/runs/51115917489)
- Skipped on `eecaf82976` — regenerate, release pin resolution and the separate Auto-merge workflow. [GitHub CI](https://github.com/FOGProject/fogproject/actions/runs/51115917489) · [Auto-merge](https://github.com/FOGProject/fogproject/actions/runs/51115916341)
- The form suite on `eecaf82976` reproduced HTTP 400 for a task write failure. On `2d34464971` the same failure returns HTTP 500 and leaves no new tasks, sources, or holds. Both PHPStan configurations, prepush and the targeted local regressions passed.
- Passed on `2d34464971` — 11 jobs, including PHP 7.4, PHPStan, vendor verification, both upgrades, schema plan, MariaDB 10.5, MariaDB 11.8, MySQL 8.0.13 and the database summary. Each database leg ran the new form suite. [GitHub CI](https://github.com/FOGProject/fogproject/actions/runs/51126793794)
- Skipped on `2d34464971` — regenerate, release pin resolution and the separate Auto-merge workflow. [GitHub CI](https://github.com/FOGProject/fogproject/actions/runs/51126793794) · [Auto-merge](https://github.com/FOGProject/fogproject/actions/runs/51126792687)
