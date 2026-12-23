# Test plan

Use synthetic images with distinct generation settings and hashes. Exercise the normal entry points for the relevant slice. For each new regression, run the same assertion against the unchanged base with an equivalent fixture, then against the candidate. Record the base and candidate SHAs and the assertion that fails and passes. A missing harness, blanket syntax error or skipped run is not evidence that a guard works.

## Guard matrix

| Guard | Authorized and denied | Concurrent operations | Failure must refuse or clean up | Edge and hostile input |
|---|---|---|---|---|
| G01 Generation selection and snapshot (A, C, D, E) | Web unicast, multicast and both PXE entries keep their existing permissions. Legacy archive shows **settings not recorded** and uses current settings. | Two tasks or sessions pin their own accepted selection while mutable image settings change. | Missing archive, manifest, or DB read refuses archived delivery. | Generation 0, forged IDs, stale choice, deleting/broken archive, and format/partition/engine changes. |
| G02 PXE setting and entry checks (E) | Both entries honor the default-off option and their independent login or PIN policy. | Two simultaneous boot clients cannot borrow one another's selection or authorization. | Read or validation failure refuses archived selection. | Direct submissions with the feature off, invalid PIN, stale form and Current default. |
| G03 Explicit delete hold (A) | An authorized delete succeeds after the last open source ends. A denied user cannot delete. Deleting the image or storage node returns 409 and names the task or session without canceling it. | Two open sources block delete. Race acquisition against generation and parent delete using independent connections, taking the archive lock before the source. | An insert or read failure cannot create a usable source or remove a held archive. | Generation 0, mismatched archive binding, already deleting row, and terminal owners. |
| G04 Trim hold (A) | Native retention can trim unheld rows and still honors Restore and manual protection. | Acquire a source after candidate selection and before the update. | DB error leaves the generation protected. | Threshold boundary, duplicate candidates, and several owners of one generation. |
| G05 Sweep keep hold (A, B) | Worker keeps held generations and may remove terminal or missing source trees. Reject reports from other nodes. | Two active owners and simultaneous cancel/delete keep the generation until its last owner ends. A missing or terminal owner releases the source hold through reconciliation. | Failed keep query must never be treated as an empty keep list. | Recently Deleted restores an image and its archives with no source row. Test an orphan tree, generation 0 and Restore tree independence. |
| G06 Resolved root and Ready at boot/check-in (B, C, D, E) | Authorized task boots only when Ready. Preparing gets timed retry and check-in refusal. | Each task keeps its pinned root, and a changed root refuses delivery. | Missing source, root mismatch, resolver exception or DB error refuses delivery. | Forged task/generation, stale root, and a task that ends during preparation. |
| G07 Ready at content and sender (B, C, D) | Existing read token serves only its bound Ready source. Only the bound multicast sender proceeds. | Parallel token readers and sessions use distinct sources. | Missing tree, changed root, ended source or wrong node refuses content and sender start. | Foreign or expired token, forged file path, site node without archive, and native late-join boundary. |
| G08 Integrity, publish and reports (B) | Local worker or authenticated owning node can report only allowed transitions. | A late report cannot reopen a canceled source. A reader never sees partial output. | Missing/bad chunk, manifest mismatch, stopped worker and failed rename never produce Ready. | Extra recipe, missing files, duplicate result, wrong archive or node, and manipulated path. |
| G09 Capacity and worker priority (B) | Only eligible work starts on the owner. Queued rebuilds precede new ingest/sweep. | Second prepare sees the first Ready tree consuming space. | Unreadable capacity and write failure refuse before boot and remove the partial tree. | Exact margin boundary, saturation and required-size message. |
| G10 Abort and teardown (B, C, D) | Authorized cancel stops the child and ends its hold. Denied cancel keeps the active source. | Cancel against Ready publication and multiple owners of the same generation. | Cleaner retries owned leftovers after restart. A failed cleanup cannot admit a stale source. | SIGTERM during rebuild, missing row, terminal task, terminal session and unchanged Restore namespace. |
| G11 History and audit (F) | Existing report and audit access checks apply. | Simultaneous Current and archived runs record their own source. | Canceled/failed attempts cannot be recorded as completed deployments. | Generation 0, archive pruning, generation snapshot fallback and historical rows. |

## Named LAB runs

| Run | Slice | Expected result |
|---|---|---|
| LAB-NFS | C | Native unicast deploys the selected archived generation over NFS. |
| LAB-HTTPS | C | Native unicast deploys the selected archived generation over HTTPS under the existing task read token. |
| LAB-MCAST-2 | D | Two clients use the same verified tree from the actual sender and finish within native admission rules. |
| LAB-PXE-LOGIN | E | Deploy Image honors menu authorization and deploys an archived generation with the setting enabled. |
| LAB-PXE-PIN | E | Deploy Image using PIN honors the image PIN and deploys the selected archive with the setting enabled. |
| LAB-CANCEL | C and repeat on affected delivery slices | Cancel during rebuild stops preparation and removes its staging tree. The client never begins imaging. |
| LAB-SPACE | C and repeat on affected delivery slices | A low-space refusal reports required size and the client never begins imaging. |

Use the existing lab with specifically assigned disposable target disks. Record Core SHA, FOS build, transport, serving role, client outcome, evidence of the current image remaining intact, and pass/fail for each run. Include the maintainer's equivalent lab evidence where available, with its own Core and FOS versions. Record absent or skipped runs explicitly. No delivery slice is qualified by baseline CI alone.

## Phase F history and audit regressions

| Fixture | Required evidence |
|---|---|
| Current and archive generation zero | Existing reporting returns each recorded source correctly. A later Current generation change leaves the history values intact. |
| Archived multicast with two participants | Each successful participant has the session's archived generation. A repeated checkout yields one successful history record per participant. |
| Registered and hostless PXE | Both PXE entries retain the verified source used at completion. Existing report and audit permissions control read access. |
| Cleanup, pruning and existing history | Terminal Source cleanup and archive pruning preserve completed history. Earlier rows without metadata remain readable with the source unspecified. |
| Failure, cancel and retry | A refused, failed or canceled operation produces its own outcome. A retried transition preserves one success record when the task completes. |
