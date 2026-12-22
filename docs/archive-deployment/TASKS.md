# Task tracker

| Task | Status | Owner and acceptance | ADR 0066 integration |
|---|---|---|---|
| T01 Upstream audit | Complete | Source and maintainer audit in Architecture. | |
| T02 Architecture | Approved | #3187 records the review and decisions. | |
| T03 Verified reconstruction | In progress | A records metadata and the source. B has a local rebuild and teardown primitive. Worker integration and verification at entry points are pending. | `RouteTasking` owns API task admission. `ImageVerify` owns preparation. |
| T04 Lifecycle | In progress | A adds holds. B handles terminal states, cancel and sweep. | `RouteTasking` owns task cancel, `RouteImages` owns generation deletion, and `RouteEntityDelete` owns whole-image deletion. |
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
| A | [Draft #3320](https://github.com/FOGProject/fogproject/pull/3320) | Foundation implemented. Local guard and snapshot tests and GitHub CI passed. |
| B | Local work | Depends on A. Local commits `133f538db5` and `9876d880de` cover rebuild, teardown and result authorization. The rebuild candidate passed 14 checks, including the native child process. The signed result report is limited to the owning node and a preparing source. Three assertions failed on the unchanged A baseline and all 80 node-report checks passed on B. Worker scheduling, worker-side reporting and terminal-source reconciliation remain open. |
| C | Pending | Depends on B. |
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
