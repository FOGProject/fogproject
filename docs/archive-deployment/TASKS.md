# Task tracker

| Task | Status | Owner and acceptance | ADR 0066 integration |
|---|---|---|---|
| T01 Upstream audit | Complete | Source and maintainer audit in Architecture. | |
| T02 Architecture | Approved | #3187 records the review and decisions. | |
| T03 Verified reconstruction | In progress | A records metadata and the source. B integrates the native worker and verifies the generation manifest before Ready. The Ready and root checks at the delivery entry points follow in C–E. | `RouteTasking` owns API task admission. `ImageVerify` owns preparation. |
| T04 Lifecycle | In progress | A guards open sources. B reconciles terminal owners, signals canceled children and sweeps terminal trees. C and D connect the native task and session lifecycle and qualify teardown in delivery. | `RouteTasking` owns task cancel, `RouteImages` owns generation deletion, and `RouteEntityDelete` owns whole-image and storage-node deletion. |
| T05 Unicast | Planned | C implements Web NFS and HTTPS. | `RouteTasking` owns API start. Native boot, check-in and HTTPS content handlers gate delivery. |
| T06 Multicast | Planned | D binds the actual sender and preserves native admission. | `RouteTasking` covers API start and cancel. Native session services own sender and join logic. |
| T07 Web UI | Planned | C and D add authorized selectors with Current as default. | `RouteImages` owns the API generation catalog. Native Web forms own selection. |
| T08 PXE | Planned | E covers both entries behind the default-off setting. | `RouteImages` retains PIN management. The native PXE handlers own both deploy entries. |
| T09 History and audit | Planned | F records the source used and retains historical evidence. | `TaskLog` and the existing audit paths record delivery. Any API v1 task response fields follow the existing task shape and OpenAPI contract. |
| T10 Qualification | Open | Each slice needs its guards, CI and applicable LAB runs. | Exercise dispatch to `RouteTasking`, `RouteImages` and `RouteEntityDelete`, plus the native delivery handlers. |

## Maintainer findings

The numbers match the original review. Design is recorded for all twelve. The implementation and evidence remain open until the indicated PR supplies them. The guard IDs link to the [test matrix](TEST-PLAN.md#guard-matrix).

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
| A | [Ready for review #3320](https://github.com/FOGProject/fogproject/pull/3320) | The handoff head `61cd38c45a` passed all ten executed CI jobs. Maintainer head `4c53670201` adds site-aware conflict messages and passed local tests, GitHub CI and the merge dry run against `025976c7eb`. |
| B | [Draft #3325](https://github.com/FOGProject/fogproject/pull/3325) | Depends on A. Head `2c887190c7` incorporates A's settings change and passes stored integers through to delivery. Local tests and GitHub CI passed. |
| C | Preparation | Depends on B and its final A prerequisite. Web Unicast delivery and the LAB-NFS and LAB-HTTPS cases are planned. Implementation and LAB execution are pending. |
| D | Pending | Depends on B and shared C wiring. |
| E | Pending | Depends on C. |
| F | Pending | Depends on the delivery PRs. |

The earlier [ADR 0066 documentation run](https://github.com/FOGProject/fogproject/actions/runs/50917773868) passed the PHP 7.4 documentation subset. PHPStan and schema, database and upgrade execution were skipped. Earlier local router and schema baselines remain in the project history. Feature evidence will be recorded against each implementation head.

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
- A at `4c53670201` applies site-aware visibility to the conflict message. All 74 local recycle-bin and delete checks and the GitHub CI run passed. Nested parent deletion remains under review in A. Check the reviewed prerequisite heads before activating the delivery callers. [Site visibility](https://github.com/FOGProject/fogproject/pull/3320#issuecomment-7948672863) · [A follow-up CI](https://github.com/FOGProject/fogproject/actions/runs/51043991183) · [Nested delete](https://github.com/FOGProject/fogproject/pull/3320#issuecomment-7947624184)
- C preparation covers native Web task admission, boot and check-in, and existing NFS and HTTPS delivery. The LAB-NFS and LAB-HTTPS procedures include one Current control per transport, archive payload identification and Current integrity checks. LAB execution and FOS evidence remain open. [Test plan](TEST-PLAN.md#named-lab-runs)
