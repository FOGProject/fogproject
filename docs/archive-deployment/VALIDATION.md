# Validation record

This records the baseline for the opening architecture draft. See [TASKS.md](TASKS.md#prs-and-evidence) for implementation heads and CI, and [TEST-PLAN.md](TEST-PLAN.md#completed-lab-evidence) for passed LAB runs and the pending hardware cases on Beta.

| Evidence | Status |
|---|---|
| Upstream base | `working-1.9` resolved to `81d1645dbe8367adbe1507921ddb3eb1a08b5e89`. The source audit used that commit. |
| Issue scope | Reviewed the [maintainer scope](https://github.com/FOGProject/fogproject/issues/3129#issuecomment-7868760255) and the [reconstruction](https://github.com/FOGProject/fogproject/issues/3129#issuecomment-7872212307) and [integrity](https://github.com/FOGProject/fogproject/issues/3129#issuecomment-7873074704) decisions. |
| Design review | [Architecture](ARCHITECTURE.md) records current code paths and questions for maintainers. |
| Local pre-push check | `sh tests/prepush.sh 81d1645dbe8367adbe1507921ddb3eb1a08b5e89` passed the source-lint checks. The draft's opening change is documentation only. |
| Targeted local baseline | `image-chunker`, `multicast-join-closes-at-transfer`, `multicast-rejoin-is-refused`, `boot-pin-wiring`, `content-endpoint`, `content-endpoint-node-auth` and `content-sender` passed under PHP 8.2 from the committed Linux-line-ending tree. The first PIN run on the Windows checkout failed a line-ending-sensitive assertion. The node-auth test emitted a fixture warning and passed its assertions. |
| Native archive baseline | `image-archive-ingest`, `image-archive-rebuild`, `image-archive-rebuild-via-node-report` and `image-archive-restore` passed against a disposable local MariaDB over a private Unix socket. The Restore test emitted a fixture warning and passed its assertions. |
| GitHub Actions | [Opening draft run](https://github.com/FOGProject/fogproject/actions/runs/50651000179) for `fd2b9aaeef0846bffb4d9caec81ce51d7abf9203`. |
| Implementation tests at the opening baseline | Runtime changes were still pending. |
| Live FOS/LAB at the opening baseline | Delivery and physical qualification were still pending. |

For each implementation run, record the candidate SHA, FOS build where relevant, command or procedure, outcome, and any reproducible base-branch failures. Keep environment-specific identifiers and raw evidence private.
