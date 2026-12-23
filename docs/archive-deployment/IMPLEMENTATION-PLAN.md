# Implementation plan

[Draft #3187](https://github.com/FOGProject/fogproject/pull/3187) is the architecture and review reference. Keep its documentation branch as the cross-PR tracker. Each implementation slice gets one draft targeting `working-1.9`, references #3129 and #3187, and identifies its predecessor. Use a dependent draft with an isolated reviewable diff when a prerequisite is still open. Recheck existing branches and PRs before opening each draft. [Maintainer sequencing](https://github.com/FOGProject/fogproject/pull/3187#issuecomment-7929889420)

| PR | Scope | Prerequisite | Standalone qualification |
|---|---|---|---|
| A | Capture settings snapshot, internal task/session source table and archive holds | Architecture approval | Capture metadata provenance, migration, hold acquisition and all three existing archive SQL guards. Current stays the default. |
| B | Shared native rebuild, deploy-prepare and teardown | A | Worker priority and serialization, path/manifest/space guards, node reports, cancel and sweep. Internal fixtures exercise the services before user entry points exist. |
| C | Web UI unicast over NFS and HTTPS | B | Current and authorized archived selections, Ready at boot/check-in/content, native read token and both unicast LAB runs. |
| D | Native multicast | B, with shared UI and admission wiring from C | Actual sending node, source reuse and native joins, session teardown and two-client LAB run. |
| E | PXE and iPXE behind the default-off setting | Merged C and #3408, with D covering native multicast independently | Both existing entries, policy and permission parity, Preparing retry, and both PXE LAB runs. |
| F | Deployment history and audit, deferred | C, D and E | Actual delivery source on each path, Current history, audit and preservation after archive pruning. |

Ship each slice with tests that fail before its production change and pass with it. Record the unchanged prerequisite revision for each baseline. Keep entry points inactive until the relevant delivery slice. Review and successful applicable CI qualify a PR for merge. Run the physical LAB cases on a Beta that contains the merged change and record the Core commit and FOS build. Use a separate fix PR for any reproduced defect. Draft status and disabled Auto-merge are the default. Ready for review requires operator approval. [Maintainer qualification policy](https://github.com/FOGProject/fogproject/pull/3407#pullrequestreview-6485413704)

Use the [guard matrix](TEST-PLAN.md#guard-matrix) and keep [TASKS.md](TASKS.md) current with exact heads, dependencies, successful and skipped checks, and outstanding LAB results.

## Phase E entry points

Offer Current first in the existing Deploy Image and Deploy Image using PIN flows. Read the setting again on submission. Keep unattended PINs on their automatic Current path. A submit goes through the same login, host and image scope checks or PIN validation that authorized its menu. Admit a numeric choice only for the authorized image, with an available archived generation and a capture manifest. Refuse an unavailable choice and leave Current unchanged.

Keep the registered-host task on the merged unicast path. For pending and unregistered clients, keep native hostless task identity and require a verified source before handing FOS its boot token and kernel arguments. Retries must find the same task while it is preparing. Reuse the native worker and the existing per-task read token so the flow can run with existing FOS media. The Phase E branch builds on the merged multicast code and includes regression checks for the shared hostless task and boot paths.

## Phase F history and audit

Use `TaskLog` for imaging history and the native audit writer for lifecycle events. At the existing successful completion boundary, copy source kind and the generation that the delivery path used into the history record before source cleanup. Reuse the image, task and host identifiers already recorded there. For archived multicast, take the generation from the verified session source and attach it to each successful participant's existing completion record. Keep the durable values independent of the Source row and archive retention. A live lookup of the image generation at report time can change the meaning of older deployments.

Use explicit Current and archived source kinds. Archive generation 0 remains an integer value. Existing rows without source metadata keep an unspecified source. Include image and generation identifiers and the native outcome in audit events. Keep existing report and audit access checks, avoid tokens and paths in audit payloads, and use the existing task transition to prevent duplicate successful completion records after a retry.

Qualify one Current control, archived unicast, a multicast session with two completed participants and both PXE entries. Refused, failed and canceled tasks retain their own lifecycle outcomes.

## PR A review follow-ups

| Requirement | Slice | Acceptance |
|---|---|---|
| Reconcile stale owners | B | Mark a Preparing or Ready source terminal when its task or multicast session ends or disappears. Abort an active child and remove staging and published paths when safe. Confirm that the archive hold is released. |
| Fail closed after a cascade | A, B, C–E | A refuses image and storage-node delete with a 409 naming the open owner. B requires a bound Ready row and an unchanged root. C–E apply the guard at every delivery handoff. Recently Deleted restores archives without source rows. |
| Lock order | A, B, C–E | Lock the archive before its source rows. Delivery callers acquire the archive before any other lock that deletion takes after it. Race admission against both generation and parent deletion. |
| Settings values | A, B, C–E | Store null for an unset value and the real integer otherwise. Format `0` and compression `-1` are real values. Delivery passes every stored integer through and applies the native defaults to null and to compression `-1`. |

[PR A review](https://github.com/FOGProject/fogproject/pull/3320#issuecomment-7945608870) · [Delete decision](https://github.com/FOGProject/fogproject/pull/3187#issuecomment-7945630408)
