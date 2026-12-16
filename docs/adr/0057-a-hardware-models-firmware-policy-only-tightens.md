# A hardware model's firmware policy only tightens

## Status

accepted, 2026-12-15, on the maintainer's decision for option A: "make model
policies only tighten, never loosen".

This is unit 2 of #2651. It closes the gap that ADR 0056 left for unit 2.

## Amended 2026-12-16 — a model policy is not a lock

This record closes one direction of the gap: a machine cannot give itself a
policy looser than the global setting. The other direction stays open. A
machine that reports different SMBIOS strings, or matches no rule, loses its
model, and falls back to the global setting even when its model was stricter.
For example, with `FOG_FIRMWARE_APPROVAL` at `off` and a model at `none`, a
machine of that model that reports other strings can flash offered releases.

So a model policy is a fleet convenience, not a security boundary. The
boundaries stay `FOG_FIRMWARE_APPROVAL` and the per-release exclusions. The
user docs say so. Closing this direction would need model strings that a
machine cannot choose, and FOG has no such source (ADR 0056 Consequences).

## Context

A machine reports its own SMBIOS strings, so a machine chooses its own
automatic model (ADR 0056). A per-model firmware policy that could be looser
than the global `FOG_FIRMWARE_APPROVAL` setting would let a machine give itself
the looser policy by reporting the strings of a permissive model.

## Decisions

- **D1. One column.** `hardwareModels.hwmFirmwarePolicy`, `varchar(20) NOT NULL
  DEFAULT ''`. Named schema step `gh2651-model-firmware-policy`. It is
  `varchar`, not `enum`, because an `ALTER` can invert an enum index.
- **D2. Four values.** `''` uses the global setting. `off`, `required` and
  `none` are the levels. `none` means inventory only: the host flashes
  nothing. A save with any other value gets a 400. The match is exact.
- **D3. The rank is off, then required, then none.** The effective mode of a
  host is the stricter of the global setting and the policy of its model.
  `FirmwareApproval::effectiveMode()` is the one rule.
- **D4. The effective mode is computed when a decision is made, and never
  stored on the host.** `FirmwareApproval::modeForHost()` reads it with one
  `SELECT` that joins the host to its model. A change to a policy, a model, or
  the global setting applies to the next decision, including one in a running
  task.
- **D5. A stored policy that is looser than the global setting is allowed.**
  The global setting may change later. While the global setting is stricter,
  the stored value has no effect.
- **D6. The manual flag is not read.** A pinned host and a host with an
  automatic model get the same rule. This is what closes the gap.
- **D7. An unknown value, or a read error, reads as `required`.** A value
  that is not a policy reads as `required`. A read that fails reads as
  `required`. A host with no model, and a deleted model, read as the global
  setting.
- **D8. An exclusion is never relaxed.** An excluded release is refused at every
  level, `off` included.
- **D9. `none` is sent to FOS as `required` with no decision rows.** FOS needs
  no change. The CAB request gate (`FirmwareCache::resolve()`) reads the same
  mode for the host and refuses every CAB at `none`. That gate is the backstop
  for an older FOS and for a USB boot. A Secure Boot dbx Update task (type 32)
  is outside approval and stays so.

## Consequences

- **What can move a host between the global setting and a stricter policy.**
  `host.edit`, a host import, `hardwaremodel.edit`, `hardwaremodel.delete`,
  inventory, and the register-mode retarget. Each one moves the host only
  between the global setting and a stricter model policy, never below the
  global setting.
- **The global setting is the floor.** Lowering `FOG_FIRMWARE_APPROVAL` loosens
  every host that no stricter model policy holds. Raising it tightens every
  host at once. Upgrade the storage nodes with the server: an older storage
  node knows the global setting only.
- **The feature stays off with no setting.** An empty catalog, or a model with
  policy `''`, gives every host the global setting, as before.
- **Changing a policy needs `firmware.approve`** as well as
  `hardwaremodel.edit` (or `.create`), approved by the maintainer on
  2026-12-15. Only the people who approve firmware today can limit what gets
  flashed. A write that keeps the stored value, and a create with `''`, need
  nothing extra. The REST create, edit and mass update check it
  (`Route::_assertFirmwarePolicyOf()`). The model page gains the field in a
  later pull request, with the same check.
- **Downstream.** FogApi gains no route class. The `hardwaremodel` object gains
  the field `firmwarePolicy`.
