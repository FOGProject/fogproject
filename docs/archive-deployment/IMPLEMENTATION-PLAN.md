# Implementation plan

[PR #3187](https://github.com/FOGProject/fogproject/pull/3187) records the approved architecture and tracks delivery for #3129. Each implementation PR targets `working-1.9`. [Maintainer sequencing](https://github.com/FOGProject/fogproject/pull/3187#issuecomment-7929889420) · [Current PR status](TASKS.md#prs-and-evidence)

| PR | Scope | Prerequisite | Standalone qualification |
|---|---|---|---|
| A · [#3320](https://github.com/FOGProject/fogproject/pull/3320) | Capture settings snapshot, internal task/session source table and archive holds | Architecture approval | Capture metadata provenance, migration, hold acquisition and all three existing archive SQL guards. Current stays the default. |
| B · [#3325](https://github.com/FOGProject/fogproject/pull/3325) | Shared native rebuild, deploy-prepare and teardown | A | Worker priority and serialization, path, manifest and space guards, node reports, cancel and sweep. |
| C · [#3332](https://github.com/FOGProject/fogproject/pull/3332) | Web UI and API unicast over NFS and HTTPS | B | Current and authorized archived selections, Ready at boot, check-in and content, native read token, and four successful physical unicast runs. |
| D · [#3407](https://github.com/FOGProject/fogproject/pull/3407) | Native multicast | B and shared UI and admission wiring from C | Actual sending node, source reuse, native joins and teardown. Two-client physical run on Beta is tracked separately. |
| E · [#3555](https://github.com/FOGProject/fogproject/pull/3555) | PXE and iPXE behind the default-off setting | C, D and #3408 | Both existing entries, policy and permission parity, and Preparing retry. Both physical PXE cases are tracked separately on Beta. |
| F · [#3563](https://github.com/FOGProject/fogproject/pull/3563) | Deployment history and audit | C, D and E | Actual delivery source on each path, Current history, audit and preservation after archive pruning. |

Implementation qualification uses targeted regressions, with red-on-base evidence where applicable, plus review and successful applicable CI. Physical LAB runs take place on a Beta containing the merged change. Record the Core commit and FOS build. Handle defects reproduced on Beta in separate fix PRs. The architecture tracker follows the same review and CI policy. Auto-merge is disabled and Ready for review requires operator approval. [Maintainer qualification policy](https://github.com/FOGProject/fogproject/pull/3407#pullrequestreview-6485413704)

Use the [guard matrix](TEST-PLAN.md#guard-matrix) and keep [TASKS.md](TASKS.md) current with exact heads, dependencies, successful and skipped checks, and outstanding LAB results.

## Phase E entry points

Offer Current first in the existing Deploy Image and Deploy Image using PIN flows. Read the setting again on submission. Keep unattended PINs on their automatic Current path. A submit goes through the same login, host and image scope checks or PIN validation that authorized its menu. Admit a numeric choice only for the authorized image, with an available archived generation and a capture manifest. Refuse an unavailable choice and leave Current unchanged.

Keep the registered-host task on the merged unicast path. For pending and unregistered clients, keep native hostless task identity and require a verified source before handing FOS its boot token and kernel arguments. Retries must find the same task while it is preparing. Reuse the native worker and the existing per-task read token so the flow can run with existing FOS media. The merged PXE change includes regression checks for the shared hostless task and boot paths. [PXE user docs](https://github.com/FOGProject/fog-docs/pull/819)

## Phase F history and audit

The native check-in records source kind and generation at the delivery handoff. Successful checkout copies the snapshot into Task History and writes the `task.deploy.source` audit event before source cleanup. The verified multicast session supplies the archived generation for each participant. The history remains meaningful after the Source row or archive is removed.

Use explicit Current and archived source kinds. Archive generation 0 remains an integer value. Existing rows without source metadata keep an unspecified source. Include image and generation identifiers and the native outcome in audit events. Keep existing report and audit access checks, avoid tokens and paths in audit payloads, and use the existing task transition to prevent duplicate successful completion records after a retry.

The database regression covers Current, archived unicast, two multicast participants, cleanup, rollback, cancellation and repeated checkout. The combined E and F checks cover the PXE entry paths and hostless task lifecycle. The two physical PXE cases remain in the Beta plan. [Results and follow-ups](TASKS.md#prs-and-evidence)

## Implemented PR A review requirements

| Requirement | Slice | Acceptance |
|---|---|---|
| Reconcile stale owners | B | Mark a Preparing or Ready source terminal when its task or multicast session ends or disappears. Abort an active child and remove staging and published paths when safe. Confirm that the archive hold is released. |
| Fail closed after a cascade | A, B, C–E | A refuses image and storage-node delete with a 409 naming the open owner. B requires a bound Ready row and an unchanged root. C–E apply the guard at every delivery handoff. Recently Deleted restores archives without source rows. |
| Lock order | A, B, C–E | Lock the archive before its source rows. Delivery callers acquire the archive before any other lock that deletion takes after it. Race admission against both generation and parent deletion. |
| Settings values | A, B, C–E | Store null for an unset value and the real integer otherwise. Format `0` and compression `-1` are real values. Delivery passes every stored integer through and applies the native defaults to null and to compression `-1`. |

[PR A review](https://github.com/FOGProject/fogproject/pull/3320#issuecomment-7945608870) · [Delete decision](https://github.com/FOGProject/fogproject/pull/3187#issuecomment-7945630408)
