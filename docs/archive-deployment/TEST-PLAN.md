# Test plan

Use synthetic images with distinct file hashes and imaging metadata per generation. Assert source selection and authorization through actual web, PXE, boot, check-in and sender entry points. Cover fresh schema and direct upgrade when the implementation introduces schema changes.

| Area | Cases and expected evidence |
|---|---|
| Current | Existing unicast, multicast, scheduling and PXE remain functional with the default choice. Compare file source, boot arguments, authorization and history on the base and candidate. |
| Archived unicast | Run NFS and HTTPS on the serving node with native FOS and distinct archive metadata. Record successful boot, completed deployment and immutable current image contents. Verify HTTPS authorization and the selected node for every served file. |
| Archived multicast | Run native sessions with NFS and configured HTTPS imaging. Confirm one verified tree per effective session, common metadata, admitted late clients bound to the same generation, native rejection after admission closes, and cleanup after sender and clients finish. |
| Integrity and capacity | Reject a known failed generation, missing recipe, missing or corrupt chunk, mismatched manifest, unsafe path, insufficient space, write failure and stale Ready report. Assert that no client receives an imaging-ready task or files and that the required size is reported when applicable. |
| Concurrency | Exercise simultaneous tasks competing for space, stale sweep plans, explicit delete, retention cleanup and a competing source mutation. Verify safe cancellation before readiness, during reconstruction and while a consumer is active. |
| Service recovery | Restart after admission, during staging, before/after Ready publication and during terminal cleanup. Confirm fencing, retry and orphan reconciliation. Verify a surviving sender or reader keeps its tree. |
| Authorization and UI | Web permissions and selectors, both PXE entries with the setting off and on, valid and denied menu logins, valid and denied image PIN, and a forged or stale selection rejected by the normal scheduling path. |
| Storage and history | Legacy node roots and aliases, local and remote serving nodes, absent local archive, authorization cross-checks, task history after archive pruning and audit of actual deployed generation. |

Use the existing lab, with designated disposable target disks for writes. Record the Core SHA, FOS build, transport, serving role, expected result and actual result for each run. Run the pre-push checks and both PHPStan passes when PHP changes. Use GitHub CI for the full suite and the [validation record](VALIDATION.md) for results.
