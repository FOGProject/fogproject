# Implementation plan

[Draft #3187](https://github.com/FOGProject/fogproject/pull/3187) is the architecture and review reference. Keep its documentation branch as the cross-PR tracker. Each implementation slice gets one draft targeting `working-1.9`, references #3129 and #3187, and identifies its predecessor. Use a dependent draft with an isolated reviewable diff when a prerequisite is still open. Recheck existing branches and PRs before opening each draft. [Maintainer sequencing](https://github.com/FOGProject/fogproject/pull/3187#issuecomment-7929889420)

| PR | Scope | Prerequisite | Standalone qualification |
|---|---|---|---|
| A | Capture settings snapshot, internal task/session source table and archive holds | Architecture approval | Capture metadata provenance, migration, hold acquisition and all three existing archive SQL guards. Current stays the default. |
| B | Shared native rebuild, deploy-prepare and teardown | A | Worker priority and serialization, path/manifest/space guards, node reports, cancel and sweep. Internal fixtures exercise the services before user entry points exist. |
| C | Web UI unicast over NFS and HTTPS | B | Current and authorized archived selections, Ready at boot/check-in/content, native read token and both unicast LAB runs. |
| D | Native multicast | B, with shared UI and admission wiring from C | Actual sending node, source reuse and native joins, session teardown and two-client LAB run. |
| E | PXE and iPXE behind the default-off setting | C, with D covering native multicast independently | Both existing entries, policy and permission parity, Preparing retry, and both PXE LAB runs. |
| F | Deployment history and audit | C, D and E | Actual delivery source on each path, Current history, audit and preservation after archive pruning. |

Ship each slice with tests that fail before its production change and pass with it. Record the unchanged prerequisite revision for each baseline. Keep entry points inactive until the relevant delivery slice. Run the required LAB cases before each delivery merge and coordinate the maintainer's physical PXE qualification. Draft status and disabled Auto-merge are the default. Ready for review requires operator approval.

Use the [guard matrix](TEST-PLAN.md#guard-matrix) and keep [TASKS.md](TASKS.md) current with exact heads, dependencies, successful and skipped checks, and outstanding LAB results.
