# Hardware compliance profiles report against native inventory

## Status

Proposed for FOG 1.10. The maintainers approved the Phase 1 scope in [#4670](https://github.com/FOGProject/fogproject/issues/4670), including the [reference-host and historical imaging measurement additions](https://github.com/FOGProject/fogproject/issues/4670#issuecomment-8281916054). Assign an ADR number during review.

## Context

FOG already has native host inventory, hardware models, groups and imaging records. Operators need to reuse expectations across those models and groups, see which hosts meet them, and explain individual findings. A missing, unreliable or stale observation does not establish a hardware mismatch. Inventory reflects an observation at an earlier time and may differ from the hardware present when a task runs.

## Decision

- Store named profiles, typed rules and assignments in the native Core database. An editable profile uses revision checks to prevent stale saves, and a hardware model or group can share a profile with other targets. The evaluator reads native inventory and imaging records without creating a second inventory or storing a second copy of host measurements.
- Distinguish attributes by type and allowed operators. Rules support exact values, sets of allowed alternatives and inclusive numeric bounds where meaningful. A profile can express mutually exclusive configurations as alternatives. All applicable model and group profiles must be satisfied, with duplicates applied once. If their constraints cannot be satisfied together, report a configuration conflict with the contributing requirements and an `Unknown` result for that conflict.
- Report `Compliant`, `Non-compliant`, `Unknown` and `Not applicable`. A definite mismatch is `Non-compliant`; a rule that cannot be resolved from trustworthy evidence is `Unknown`. With no applicable profile rules, report `Not applicable`. Show expected and observed values, the observation timestamp when available, and the reason for each finding. A configurable freshness threshold defaults to 30 days in this contribution. Review the default with maintainers.
- Reuse supported native inventory fields, including Secure Boot. Label the native memory measurement as usable RAM. Read the latest eligible historical imaging speed from `hostImagingRates`, in Mbps, for the minimum-speed rule. Report the timestamp of that imaging measurement and make its historical meaning explicit. Missing or stale imaging evidence yields `Unknown`.
- Use one scoped report selection for the web report and CSV, with a filtered entry point from group management. Apply the existing access rules and site limits to both. Offer a permitted reference host during creation and propose only valid observations. The operator can edit or remove suggestions before saving a new profile.

## Consequences

Profile administration writes only compliance configuration. Evaluating compliance and exporting the report have no effect on registration, deployment, capture or multicast. The existing Core web interface serves Phase 1. The v2 API and SDK, installed RAM collection, additional drive attributes, live agent network speed, battery health (#4678), change history, warnings and blocking policies remain outside this phase. A future design for checks before destructive tasks must use current hardware evidence and account for the pre-imaging hook proposal in [#4462](https://github.com/FOGProject/fogproject/issues/4462).
