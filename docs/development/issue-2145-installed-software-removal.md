# Installed Software removal

The Installed Software grid shows observations reported by the agent. **Remove**
lets an operator select an existing software entry and set its host assignment
to **Absent**. The next agent convergence can remove the package. A new
inventory report updates the observation. The Software Status tab and existing
agent result audit show the outcome.

Refs [#2145](https://github.com/FOGProject/fogproject/issues/2145),
the [first-draft scope](https://github.com/FOGProject/fogproject/issues/2145#issuecomment-7919779123)
and the [maintainer's decision on dual boot](https://github.com/FOGProject/fogproject/pull/3251#issuecomment-7920408989).

## Host policy and dual boot

The action writes the existing host-level software association and uses the
standard resolver, precedence, payload authorization and reporting. The
agent still receives the host's policy. The backend or detection rule must
make the removal inapplicable on the other operating system. Software Status
keeps its existing host-level latest result, with action outcomes also in
the audit.

| Software entry | Inventory OS and source | Minimum agent | Execution boundary |
| --- | --- | --- | --- |
| WinGet | Windows, Registry | 0.1.29 | WinGet refuses other operating systems |
| Snapin with an explicitly Windows-only uninstall snapin and Registry, MSI or file-version detection | Windows, Registry | 0.1.45 | The detector requires Windows and must succeed before the uninstall snapin can run |

The agent release comes from the seat matching the inventory row's OS.
An unknown seat or version, disabled package, invalid detector or missing or
disabled uninstall snapin makes the entry ineligible. The snapin's OS setting
must match the observation. Regular snapin task delivery enforces this field.
Software snapin delivery does not use it as an execution guard, so this picker
also requires one of the agent's Windows-only detection rules. Script detection
and Linux Snapin-based entries are excluded from this picker. Entries that
block the snapin queue are refused because a sibling seat can report a
backend or detection failure. A disabled option identifies its refusal in the
picker. Backend binaries are checked by the agent at convergence.

The Linux agent currently reports dpkg and RPM packages. Neither Flatpak nor
Snap can remove packages from those inventories, so the picker omits both
backends and refuses every removal from a dpkg or RPM row. Regular software
assignments still support those backends.

The agent's existing Chocolatey bootstrap checks for any Chocolatey entry
and can install Chocolatey for an Absent-only policy. Also, the current
Chocolatey backend looks up 'choco' outside Windows. The picker excludes
Chocolatey until the agent limits bootstrap to Present and enforces the
required OS boundary. That work belongs in fog-agent. Native Chocolatey
policies keep their existing behavior.

## Mapping and authorization

A named schema step creates a mapping keyed by reported source and name,
using the inventory collation. The reference to the software entry is
removed when that entry is deleted. A mapping only supplies a suggested
choice for later pickers and every removal requires confirmation. Registry
uninstall commands are outside this action.

The picker requires host edit and software catalog view permissions and
uses existing object scope checks. The dispatcher protects the removal POST
with the standard CSRF check. The server verifies the inventory row still
belongs to the host and is open, then rechecks the chosen entry and agent
before writing. The Absent assignment and the mapping are committed
together. Repeating the action keeps one assignment and one mapping.
An assignment that loses precedence to a competing catalog entry is
refused and rolled back. The global package state and inherited policies
stay as configured. The ordinary host Software tab can edit or remove the
direct Absent assignment.

## Verification

- Exercise picker permissions, CSRF, object scope, stale inventory, malformed
  IDs, disabled or unsupported entries and mapped entries from a second host.
- Test the named migration and repeat execution. Check atomic writes, package
  deletion, idempotency, another host and direct/group/bundle precedence.
- Cover the supported backend/OS combinations, minimum releases, invalid
  detection rules, unavailable uninstall snapins and Chocolatey exclusion.
- With a Windows test agent, confirm removal without installation or
  upgrade, convergence of a missing package, no sibling OS removal or
  unrelated host changes, and later inventory reconciliation. Capture light
  and dark screenshots on the separate evidence branch.
