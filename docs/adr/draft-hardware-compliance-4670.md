# Hardware compliance profiles report against native inventory

## Status

Proposed for FOG 1.10. The maintainers approved the Phase 1 scope in [#4670](https://github.com/FOGProject/fogproject/issues/4670), including the [reference-host and historical imaging measurement additions](https://github.com/FOGProject/fogproject/issues/4670#issuecomment-8281916054). Assign an ADR number during review.

## Context

FOG already has native host inventory, hardware models, groups and imaging records. Operators need to reuse expectations across those models and groups, see which hosts meet them, and explain individual findings. A missing, unreliable or stale observation does not establish a hardware mismatch. Inventory reflects an observation at an earlier time and may differ from the hardware present when a task runs.

## Decision

- Store named profiles, typed rules and assignments in the native Core database. A hardware model or group can share a profile with other targets. A publish or removal uses a revision check. Removal withdraws every assignment and keeps the published revisions and audit records. The native audit log records profile and assignment changes. The evaluator reads the existing inventory and imaging records.
- Distinguish attributes by type and allowed operators. Rules support exact values, sets of allowed alternatives and inclusive numeric bounds where meaningful. A profile can express mutually exclusive configurations as alternatives. All applicable model and group profiles must be satisfied, with duplicates applied once. If their constraints cannot be satisfied together, report a configuration conflict with the contributing requirements and an `Unknown` result for that conflict.
- Report `Compliant`, `Non-compliant`, `Unknown` and `Not applicable`. A definite mismatch is `Non-compliant`; a rule that cannot be resolved from trustworthy evidence is `Unknown`. With no applicable profile rules, report `Not applicable`. Show expected and observed values, the observation timestamp when available, and the reason for each finding. A configurable freshness threshold defaults to 30 days in this contribution. Review the default with maintainers.
- Reuse supported native inventory fields, including Secure Boot. Label the native memory measurement as usable RAM. Read the latest eligible historical imaging speed from `hostImagingRates`, in Mbps, for the minimum-speed rule. Report the timestamp of that imaging measurement and make its historical meaning explicit. Missing or stale imaging evidence yields `Unknown`.
- Use one scoped report selection for the web report and CSV, with a filtered entry point from group management. Evaluate the complete authorized selection in bounded batches. The browser only renders the requested page, and the CSV export includes all matches. Offer a permitted reference host during creation and propose only valid observations. The operator can edit or remove suggestions before saving a new profile.

## Consequences

Profile administration writes compliance configuration and its audit records. Evaluating compliance and exporting the report have no effect on registration, deployment, capture or multicast. The existing Core web interface serves Phase 1. The v2 API and SDK, installed RAM collection, drive size and technology, live network link checks, battery health, change history, warnings and blocking policies remain outside this phase.

Later inventory work can add installed RAM, per-drive size and technology, and [battery health from #4678](https://github.com/FOGProject/fogproject/issues/4678), in that order. Live wired link observations need their own source and freshness rules after the drive work, including how to handle Wi-Fi and docking. The performance report and [#4090](https://github.com/FOGProject/fogproject/issues/4090) cover diagnostics. Compliance uses the stored physical link speed, distinct from imaging throughput. Firmware, Secure Boot and disk health keep their native models. Checks before destructive tasks must use current hardware evidence and account for the pre-imaging hook proposal in [#4462](https://github.com/FOGProject/fogproject/issues/4462).
