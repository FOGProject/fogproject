# Installed Software removal

This proposal adds an explicit **Remove** action to a host's Installed Software
grid. The operator selects an existing software entry and confirms an **Absent**
policy for the installation that reported the inventory row. Later pickers can
suggest that entry for the same inventory source and name. Each removal needs
its own confirmation.

Refs #2145 and the [maintainer's first-draft scope](https://github.com/FOGProject/fogproject/issues/2145#issuecomment-7919779123).

## Upstream findings

- On `working-1.9` at `9b7e41ab964b7153e68fdf86bb462707047a81d2`,
  `Agent\SoftwareFacts` reconciles observed inventory under the authenticated
  seat's OS. `HostManagement::getInstalledSoftware()` displays open
  `hostSoftware` rows, including `hsOS`. Inventory remains agent-reported.
- `SoftwareAssociation` stores direct links by host and software entry.
  `Assign\Resolver::resolveSoftwareDetail()` orders host, group and bundle
  links, applies the first explicit state and resolves competing entries by
  backend and package identity. A direct host-wide `Absent` applies to every
  seat receiving that package.
- `Agent\SoftwareSet` uses that host-wide resolution for desired state, snapin
  payload access and report membership. `softwareStatus` stores the latest
  result per host and software entry. The existing
  `software-backends-v1` flag distinguishes backend-aware agents from legacy
  Chocolatey agents. It does not identify which tools are installed on a seat.
- In fog-agent at `069e8f3ed7100882ead46f22fd7f073d4b524fa6`, the native
  `Absent` decision removes a detected package or reports convergence when
  missing. The Chocolatey bootstrap runs earlier if any Chocolatey entry is
  present in the set and a bootstrap URL is configured. A removal must never
  be the entry that enables bootstrap. Preserve bootstrap behavior for
  independent existing installation policy. If the server cannot distinguish
  those cases safely, agree the agent change or Chocolatey scope before
  enabling this backend for the new action.
- The server describes Chocolatey, WinGet, Flatpak, Snap and Snapin. Inventory
  sources identify observations. For example, a Windows Registry display name
  and a Linux dpkg or RPM package name do not establish which configured
  software entry will remove the program.

## Proposed design

Store one explicit suggestion per exact inventory source and reported name,
referencing an existing software entry. Use the same name identity as the
inventory after verifying its collation and length limits. Exclude versions
from the identity. Validate suggestions against the current row and seat each
time the picker opens. A removed or ineligible package offers no suggestion.
Keep suggestions out of desired-state resolution.

**Maintainer decision requested.** Allow an inventory-originated, seat-owned
direct `Absent` override to participate in the existing resolver, scoped to the
authenticated installation. Leave the existing host-wide assignment model
available to all current callers. A plain host-wide override would reach a
sibling seat. An OS/backend compatibility filter alone would still allow some
packages to run on multiple platforms and could apply old policy to a replacement
seat. A UI-only dual-boot check would also miss seats enrolled later.

Prefer a separate relation keyed by seat and software entry, with cascading
cleanup on seat and package deletion. Use the persistent `hostAgents.haID`
and verify the seat lifecycle, including record reuse and OS upgrades, before
settling the final identity. At delivery time, require an authenticated seat
for the selected host and OS. Give the scoped override direct precedence for
its package before deduplication. Use the same scoped set for desired state,
snapin payload authorization and result acceptance. Define how to preserve
the selected seat's result when a sibling seat reports for the same package.
Show the removal policy and its reversal through the host's Software view.

Use the existing host-edit and object-scope checks and verify existing
catalog-read authorization for the picker. Require the standard CSRF-protected
POST for the write. Resolve the host, open inventory row, seat and selected
package on the server. Validate software enablement, OS, supported agent
capability and backend. For Snapin, also validate the detection rule and the
enabled uninstall snapin. Fail closed if eligibility is unknown. Use one
transaction for the explicit override and saved suggestion, and enforce unique
keys for idempotent retries. Check authorization and eligibility again when
confirming; a stale picker must fail without writing.

Use a dedicated named schema step under `packages/web/commons/schema-named/`
per ADR 0064. Leave the agent convergence loop in charge of detection,
uninstallation and reporting. An already missing package should converge.
Older agents retain the existing host-wide behavior and receive scoped removal
only when their backend support can be established. Registry uninstall commands
and package installation or upgrade are outside this action.

## Verification plan

- Unit and database tests for exact mapping identity, idempotency, cascade or
  stale-reference handling, atomic writes and migration re-entry.
- Actual dispatcher coverage for POST, CSRF, existing permission and host scope,
  mismatched inventory row, closed inventory row and invalid package or seat.
- Resolver and endpoint coverage for host/group/bundle precedence, duplicates
  by package, exclusive-mode retention, two OS seats on one host, another host,
  replacement seats, payload access and report attribution.
- Backend cases for supported Windows and Linux paths, unsupported/older
  agents, missing runtime tools, a missing Chocolatey installation with
  bootstrap configured, and Snapin detection plus uninstall validation.
- Practical checks with disposable packages on qualified Windows and Linux
  agents where available. Confirm that a present package is removed without
  installation or upgrade, an already missing package reports `converged`,
  a sibling seat and another host keep their policy, and inventory changes
  only after a new observation. Capture sanitized light and dark screenshots
  on a separate evidence branch.
- Run the repository's focused checks and complete GitHub CI on the final
  candidate. Record the server and agent versions used for practical tests.

Implementation that changes the resolver or its seat contract awaits the
maintainer's decision. The draft stays open for this decision and subsequent
qualification.
