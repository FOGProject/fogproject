# Task tracker

| Task | Status and dependencies | Scope and acceptance | Results | Open decisions | Commits |
|---|---|---|---|---|---|
| T01 Upstream audit | Complete | Read the issue and maintainer decisions, search related PRs, and trace the native delivery and lifecycle paths on the pinned base. | Source and GitHub audit recorded in Architecture and Validation. | — | [`fd2b9aa`](https://github.com/placix/fogproject/commit/fd2b9aaeef0846bffb4d9caec81ce51d7abf9203) |
| T02 Architecture | Published. Depends on T01. | Document one resolver, metadata, task/session binding and the implementation and test plans. Publish as an early draft. | [Draft PR #3187](https://github.com/FOGProject/fogproject/pull/3187) is linked from the issue timeline. | Architecture questions listed for maintainer review. | [`fd2b9aa`](https://github.com/placix/fogproject/commit/fd2b9aaeef0846bffb4d9caec81ce51d7abf9203) |
| T02.1 Named migration format | Complete. #3195 is on `working-1.9` via #3196. | Record the per-file migration format and the tests required before adding feature migrations. | `schema-named-file.test.php` passed 43 checks on the draft merged locally with `working-1.9` at `f23f9df7f2`. Pre-push source lint passed on that tree. | Runtime schema design is tracked under its feature tasks. | Upstream [`0aa215562c`](https://github.com/FOGProject/fogproject/commit/0aa215562cd02f54cd62aa771e735eed18b58032) and [`852887d3a5`](https://github.com/FOGProject/fogproject/commit/852887d3a556dc45895562a0dd0a2d0043568fb2). |
| T03 Verified reconstruction | Open. Implementation awaits maintainer agreement on the architecture. | Shared native rebuild on the serving node. Reject invalid, missing, corrupt and oversized generations before FOS starts. Current and image catalog stay intact. | Metadata inputs and reuse boundary traced. Baseline results in Validation. | Metadata snapshot, worker and staging layout. | Runtime commit pending. |
| T04 Lifecycle | Planned. Depends on T02 and T03. | Protect active generations from deletion and mutation. Recover from cancellation, parallel work, process restart and orphaned paths. | Pending. | Lease, worker recovery and consumer teardown. | Pending. |
| T05 Unicast | Planned. Depends on T03 and T04. | Native NFS and HTTPS serve the pinned Ready tree and historical settings. Current and authorization regressions pass. | Pending. | Transport adapter details and supported FOS builds. | Pending. |
| T06 Multicast | Planned. Depends on T03 and T04. | One tree per effective session, one generation across admitted clients and retries, cleanup after final termination. | Pending. | Admission boundary and restart behavior. | Pending. |
| T07 Web UI | Planned. Depends on T05 and T06. | Deploy and Multicast present Current by default and show number, capture date, size, label and integrity. Invalid options cannot be submitted. | Pending. | Single-host, group and named-session form integration. | Pending. |
| T08 PXE | Planned. Depends on T05. | Both deploy items offer the same generation choice when enabled. Setting defaults to off. Existing menu login, permissions and image PIN apply independently. | Pending. | Existing iPXE form round-trip and supported clients. | Pending. |
| T09 History and audit | Planned. Depends on T04–T06. | Persist and display the actual selection and result after pruning, with Current and archived attempts distinguishable. | Pending. | Snapshot fields and retention behavior. | Pending. |
| T10 Qualification | Planned. Final acceptance depends on T03–T09. | Scoped automation, GitHub CI and existing lab matrix pass. For schema changes, include `tests/schema-named-file.test.php`, the database-backed self-guard test and the three CI schema legs. Record exact Core and FOS builds with results. | Schema format baseline passed under T02.1. Feature migration tests are pending a schema change. | Lab scheduling and supported clients. | Pending. |

Any new migration needed by T03–T09 uses `packages/web/commons/schema-named/<id>.php` exclusively. See [schema migrations](ARCHITECTURE.md#schema-migrations) for the step format and qualification criteria.

## Router integration and baseline

Tom merged the base with #3272 into the draft at [`ecbf5e7944`](https://github.com/placix/fogproject/commit/ecbf5e794430041a5bb92e824b0548c3753ea4be). The [GitHub Tests workflow](https://github.com/FOGProject/fogproject/actions/runs/50910914365) succeeded for that exact head. The docs-only filter ran the spelling and foreign-key map tests under PHP 7.4. PHPStan, DB-backed tests, schema execution and the stable-upgrade exercise did not run. Tom also reports a passing pre-push check and database-free tests. Feature qualification remains open. [Maintainer note](https://github.com/FOGProject/fogproject/pull/3187#issuecomment-7928238640)

On the same head, local route-table, unversioned OpenAPI, v1 OpenAPI, cancel response and named-schema checks passed. The generation tab and site-scoped bulk cancel tests also passed against a disposable local MariaDB.

### Published ADR 0066 documentation

The documentation commit [`e64e115e48`](https://github.com/placix/fogproject/commit/e64e115e482b2575cb5a0b52bf1e24642987b4dc) passed the [GitHub Tests workflow](https://github.com/FOGProject/fogproject/actions/runs/50917233867). The local pre-push check passed with `working-1.9` at `1e04bed22b`.

- **Passed:** The PHP 7.4 documentation subset ran `us-spelling.test.php` and `foreign-key-map.test.php`. Change classification and the schema plan also passed.
- **Skipped:** PHPStan, vendor verification, release pin resolution, upgrade rehearsal, regeneration and the [Auto-merge job](https://github.com/FOGProject/fogproject/actions/runs/50917233032). The stable-upgrade exercise, schema execution and DB-backed tests were skipped inside the green reporting jobs. The MariaDB 11.8 and MySQL 8.0.13 schema legs did not run.

See the [draft checks](https://github.com/FOGProject/fogproject/pull/3187/checks) for later documentation heads. T03 and feature qualification remain open.

| Task | Integration point or regression check |
|---|---|
| T03 | Trace generation reads through `RouteImages` and `ImageGenerations`. Keep reconstruction and manifest verification in shared deployment and node logic. Review integration with the merged `StoragePaths` foundation and the serving node's archive ownership during architecture agreement. |
| T04 | Trace API cancel through `RouteTasking::cancel()`, generation delete through `RouteImages::imageGenerationDelete()`, and whole-image deletion through `RouteEntityDelete`. Check their effects against the shared lifecycle and the native entry points. |
| T05 | Trace API task start through `RouteTasking::task()`. Exercise native boot and check-in for NFS, plus the existing content token and endpoint for HTTPS. |
| T06 | Trace task admission and cancel through `RouteTasking` where applicable. Exercise generation binding in the native multicast session and sender, including admitted late clients. |
| T07 | Trace the existing web tasking forms. Where they use REST, check the tasking and generation handlers in `RouteTasking` and `RouteImages` and preserve authorization and the frozen unversioned contract. |
| T08 | Exercise both existing iPXE boot-menu entry points. Check compatibility with the `RouteImages` PIN handlers where the management flow calls them. |
| T09 | Trace writes through the existing task log and audit facilities, then test history through its current readers, including the `Route` read core where applicable. |
| T10 | Exercise existing public `Route::` entry points and forwarders, route dispatch, API contracts and authorization, alongside native delivery. Use `tests/lib/route-source.php` for source-based tests. |
