# Task tracker

| Task | Status and dependencies | Scope and acceptance | Results | Open decisions | Commits |
|---|---|---|---|---|---|
| T01 Upstream audit | Complete | Read the issue and maintainer decisions, search related PRs, and trace the native delivery and lifecycle paths on the pinned base. | Source and GitHub audit recorded in Architecture and Validation. | — | Initial design commit carries the evidence. |
| T02 Architecture | Design complete. Depends on T01. | Document one resolver, metadata, task/session binding and the implementation and test plans. Publish as an early draft. | Review documents prepared. | Architecture questions listed for maintainer review. | Initial design commit carries the proposal. |
| T03 Verified reconstruction | Planned. Depends on T02. | Shared native rebuild on the serving node. Reject invalid, missing, corrupt and oversized generations before FOS starts. Current and image catalog stay intact. | Pending. | Metadata snapshot, worker and staging layout. | Pending. |
| T04 Lifecycle | Planned. Depends on T02 and T03. | Protect active generations from deletion and mutation. Recover from cancellation, parallel work, process restart and orphaned paths. | Pending. | Lease, worker recovery and consumer teardown. | Pending. |
| T05 Unicast | Planned. Depends on T03 and T04. | Native NFS and HTTPS serve the pinned Ready tree and historical settings. Current and authorization regressions pass. | Pending. | Transport adapter details and supported FOS builds. | Pending. |
| T06 Multicast | Planned. Depends on T03 and T04. | One tree per effective session, one generation across admitted clients and retries, cleanup after final termination. | Pending. | Admission boundary and restart behavior. | Pending. |
| T07 Web UI | Planned. Depends on T05 and T06. | Deploy and Multicast present Current by default and show number, capture date, size, label and integrity. Invalid options cannot be submitted. | Pending. | Single-host, group and named-session form integration. | Pending. |
| T08 PXE | Planned. Depends on T05. | Both deploy items offer the same generation choice when enabled. Setting defaults to off. Existing menu login, permissions and image PIN apply independently. | Pending. | Existing iPXE form round-trip and supported clients. | Pending. |
| T09 History and audit | Planned. Depends on T04–T06. | Persist and display the actual selection and result after pruning, with Current and archived attempts distinguishable. | Pending. | Snapshot fields and retention behavior. | Pending. |
| T10 Qualification | Planned. Final acceptance depends on T03–T09. | Scoped automation, GitHub CI and existing lab matrix pass. Record exact Core and FOS builds with results. | Pending. | Lab scheduling and supported clients. | Pending. |
