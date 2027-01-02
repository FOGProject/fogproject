# Hostname rules follow the operating system of the target image

## Status

proposed, 2027-01-02, for FOG 1.10. The maintainer approved the direction
in [#4610](https://github.com/FOGProject/fogproject/issues/4610#issuecomment-8306826479).
Implementation waits for the merge of [FOS #382](https://github.com/FOGProject/fos/pull/382),
[Core #4731](https://github.com/FOGProject/fogproject/pull/4731), and
[FOS #411](https://github.com/FOGProject/fos/pull/411), in that order.
The detector includes the Btrfs work from
[#4738](https://github.com/FOGProject/fogproject/issues/4738).
[#4568](https://github.com/FOGProject/fogproject/issues/4568) remains a separate contribution.

## Context

`Host::NAME_PATTERN` limits every host to 15 characters, even when its
operating system supports a longer DNS label. The host column and two copies
of the name in history have space for 16 characters. A longer name is useful
on non-Windows systems but can become incompatible when the host is deployed
with a Windows image. Cutting the name could also give two hosts the same
Windows name or point a directory join at the wrong computer account.

## Decision

### Pick the rule for the effective image

Use the authoritative OS detected by FOS under #4496 when it applies to the
selected image generation. Otherwise use the configured OS of the effective
image. If neither gives a known OS, use today's FOG hostname rule. Evaluate
the image actually selected for the operation, including an override or an
archived generation. Detection from a different image, a different
generation, or an unsuccessful capture cannot establish the target OS.
Resolve the final image and name together when the same request changes both.

For a new or changed name:

| Effective OS | Rule |
| --- | --- |
| Windows | Up to 15 characters, using the Windows validation from #4568, including its Windows Setup constraints. |
| Linux, macOS and other known non-Windows systems | One ASCII DNS label of 1–63 characters. Letters, digits and interior hyphens are allowed. A label consisting only of digits is valid. |
| Unknown | Keep the existing FOG rule, including its 15-character limit. |

Core makes the contextual validation decision for the web UI, API, imports,
and registration. Reuse the reviewed #4568 Windows contract and fixtures.
FOS retains its check at the actual Windows write. Preserve existing
hostname spelling, stable host IDs, relationships, registration data and
historical names. An OS or image change does not rename a host or prevent
unrelated edits. Preserve the existing uniqueness rules and reject
collisions without truncation or automatic normalization.

### Check the deployment before creating it

Warn when the selected Windows image is incompatible with a stored long
name. Before creating deployment tasks or a multicast session, stop the
submission when a name exceeds 15 characters and the target is Windows or
the effective target OS is unclear. Show each affected host to the
authorized operator so the name or target can be corrected. Apply the same
check to unicast, multicast, scheduled deployment and profile auto-deployment.
The check uses the effective image and its generation for each participant.
Conflicting evidence that leaves a Windows target plausible cannot allow a
long name through.

Keep existing deployment behavior for names of 15 characters or fewer.
The #4568 Windows Setup warning and skip remain non-blocking. The FOS
write still considers the Windows installation restored by that deployment.

### Keep the DNS name when Active Directory is configured

Warn on save when a configured managed join cannot safely use the stored
hostname for the computer account. Keep the valid hostname and allow the
save. If a join or rejoin cannot use the name, skip the incompatible
directory operation and report the reason in the task log. Do not truncate
the name or automatically rename or modify an existing computer account.
Maintain existing directory ownership and access checks.

### Keep native registration name generation

Keep the existing masks, counters, placeholders, leading zeros and
concurrent allocation. A mask such as `NODE-****` can grow from
`NODE-9999` to `NODE-10000` while the full result fits. Validate the
rendered name against the OS rule when the profile knows the OS. Request a
correction and withhold automatic deployment if the generated name is
incompatible. Preserve the existing MAC fallback for unknown OS, and the
existing explicit MAC mode and manual registration behavior.

### Expand storage before admitting long names

Use a repeatable named schema step under
[ADR 0064](0064-a-schema-step-after-570-is-named-and-the-database-records-each-id.md).
Expand `hosts.hostName`, `taskLog.logHostName` and `userTracking.utHostName`
to at least 63 characters, and verify any other persisted copies before
enabling long writes. Keep the full unique index, comparison behavior,
and original data. Check actual schema state so a migration interrupted
between DDL statements can resume without changing names or historical
values. Once long names exist, shrinking the columns is not a rollback.

Preserve API names, field types, response shapes and authorization under
[ADR 0050](0050-the-rest-api-is-versioned-by-path-and-the-unversioned-routes-are-frozen.md).
Verify the full value through unversioned, v1 and v2 routes, OpenAPI and
generated SDKs, CSV and JSON round-trips, FOG Agent and the legacy client,
FOS, plugins, and remote peers. Older consumers that cannot use a name
need a visible failure rather than a shortened or substituted name.

## Consequences

The database and affected consumers must be ready before Core accepts
long names. Existing deployments with short names keep their behavior.
An operator may need to correct a name or target before reimaging a host.
A valid DNS name can remain on the host even when it cannot be used for a
directory join.

The exact metadata available for archived or imported generations, the
task boundary for rechecking changes after scheduling, and the shape of
correction and compatibility errors are implementation details to review
against the merged contracts. The ADR does not introduce a separate
directory account-name field, a new generator, or a new OS detector.
