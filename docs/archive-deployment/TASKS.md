# Task tracker

| Task | Status | Owner and acceptance |
|---|---|---|
| T01 Upstream audit | Complete | Source and maintainer audit in Architecture. |
| T02 Architecture | Approved | #3187 records the review and decisions. |
| T03 Verified reconstruction | Started with A foundation | A records metadata and source. B verifies reconstruction. |
| T04 Lifecycle | Planned | A adds holds. B handles terminal states, cancel and sweep. |
| T05 Unicast | Planned | C implements Web NFS and HTTPS. |
| T06 Multicast | Planned | D binds the actual sender and preserves native admission. |
| T07 Web UI | Planned | C and D add authorized selectors with Current as default. |
| T08 PXE | Planned | E covers both entries behind the default-off setting. |
| T09 History and audit | Planned | F records the source used and retains historical evidence. |
| T10 Qualification | Open | Each slice needs its guards, CI and applicable LAB runs. |

## Maintainer findings

The numbers match the original review. Design is recorded for all twelve. The implementation and evidence remain open until the indicated PR supplies them. The guard IDs link to the [test matrix](TEST-PLAN.md#guard-matrix).

| Finding | PR | Acceptance criterion | Tests |
|---|---|---|---|
| 1 Deploy tree | B | Use the sibling deploy namespace and atomically publish on the same filesystem. Restore sweep leaves active deploy trees intact. | G05, G08, G10 |
| 2 Existing hold | A | Acquire an open source and extend manual delete, retention and keep-list guards in their SQL statements. | G03, G04, G05 |
| 3 Worker | B | FOGImageVerify serializes deploy-prepare and prioritizes it over queued ingest and sweep. | G08, G09 |
| 4 Space | B | Existing room check accounts for Ready trees. Low space or write error refuses and cleans up. | G09, LAB-SPACE |
| 5 Preparing boot | C, E | Timed retry at boot and a refusal at check-in before Ready. | G06, LAB-PXE-LOGIN, LAB-PXE-PIN |
| 6 Cancel | B | Cancel signals a rebuilding child, cleans the tree and releases the hold. | G10, LAB-CANCEL |
| 7 Storage resolver | B, C, D | Resolve and pin the approved root, then fail closed on changed placement at each handoff. | G06, G07 |
| 8 Site multicast | D | Session admission requires the generation on the actual sending node. | G07, LAB-MCAST-2 |
| 9 Terminal teardown | B, C, D | Terminal task or session triggers teardown. Sweep handles terminal or missing owners. | G05, G10 |
| 10 PR boundaries | A–F | One draft per slice with explicit prerequisites, independent evidence and Current as default. | PR scope and baseline comparison |
| 11 Guard tests | A–F | Exercise guards with authorized/denied requests, concurrent operations, faults and edge inputs. Record red and green evidence. | G01–G11 |
| 12 Delivery LAB | C, D, E | Record the six named runs and corresponding maintainer evidence when available. | LAB-NFS, LAB-HTTPS, LAB-MCAST-2, LAB-PXE-LOGIN, LAB-PXE-PIN, LAB-CANCEL, LAB-SPACE |

## PRs and evidence

[Architecture reference #3187](https://github.com/FOGProject/fogproject/pull/3187) · [Maintainer review](https://github.com/FOGProject/fogproject/pull/3187#issuecomment-7929889420) · [Approval](https://github.com/FOGProject/fogproject/pull/3187#issuecomment-7929960106)

| PR | Reference | Status |
|---|---|---|
| A | Pending draft | Foundation implementation started. |
| B | Pending | Depends on A. |
| C | Pending | Depends on B. |
| D | Pending | Depends on B and shared C wiring. |
| E | Pending | Depends on C. |
| F | Pending | Depends on the delivery PRs. |

The earlier [ADR 0066 documentation run](https://github.com/FOGProject/fogproject/actions/runs/50917773868) passed the PHP 7.4 documentation subset. PHPStan and schema, database and upgrade execution were skipped. Earlier local router and schema baselines remain in the project history. Feature evidence will be recorded against each implementation head.
