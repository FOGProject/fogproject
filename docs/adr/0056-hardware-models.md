# A host gets a hardware model from rules over its inventory strings

## Status

accepted, 2026-12-15, on the maintainer's approval of 2026-12-15 of the trust
changes below: inventory writes the model of a host from strings the machine
reports, `host.edit` sets the model of a host, and the new permission node
`hardwaremodel`.

This is unit 1 of #2651. Unit 2 (a firmware policy per model) is not decided
here.

## Amended 2026-12-15 — unit 2 closes the gap, and the retarget is cross-host

[ADR 0057](0057-a-hardware-models-firmware-policy-only-tightens.md) decides the
gap named under Consequences: a model's firmware policy only tightens.

The Trust consequence below says a machine cannot choose a model for another
host. That is not true with `FOG_HOST_IDENTIFY_SMBIOS` at `register`. The
register-mode retarget in `service/inventory.php` lets one machine rewrite the
strings of another host, and so that host's automatic model. Under ADR 0057
the other host moves only between the global setting and a stricter model
policy, never below the global setting.

## Amended 2026-12-24 — a model holds images, and a machine deploys them with no login

The maintainer approved the login-free path on 2026-12-24 (#3584).

An administrator puts images on a hardware model
(`hardwareModelImageAssoc`). The boot menu entry Deploy by Hardware Model
takes the SMBIOS strings of an unregistered or pending machine, matches
the model with the rules of this ADR, and deploys an image of that model with
no login.

The limits of the path:

- A registered machine does not see the entry and is refused. A machine is
  registered when the boot resolves it to a host, when the firmware is read
  (`FOG_HOST_IDENTIFY_SMBIOS` is not `off`) and names a host, or when an
  address it posts belongs to a host, whatever the flags of the address are.
  An address does not count when the firmware is read and its serial is not
  the serial of the host: another machine uses it. A pending host is not
  registered.
- A request with no valid address is refused, and so is a deploy whose task
  cannot be saved. The machine never boots this deploy without a boot token.
- The later requests of FOS look the token up by every address the machine
  sent, not by the filtered list. A machine whose only address is filtered or
  ignored could start the deploy and then wait forever. The token and the
  address of the task must still match.
- The task is the hostless task of the menu's other deploys. No host row is
  written.
- The image must be an enabled image of the matched model. A pick from a list
  posts the strings again, and the server matches again.
- A change to the images of a model needs `image.edit` and
  `hardwaremodel.edit`, and a caller bounded to sites is refused.
- A create or edit of a rule of a model that holds images needs the same
  check. So does a rename of a manufacturer that such a model has a rule for,
  and a create or edit of an alias of it. A model that
  holds bundles needs the bundle grant check the same way. A restore from
  Recently Deleted leaves these rows out for a caller who fails the check.
- Audit rows with the reported strings: each started deploy, and the refusals
  for no valid address, no enabled image (on any model or on the matched one),
  no match, two matches, blank strings, an image that is not one of the
  model's, a deploy the server refuses, and a task that cannot be saved. No
  row: `FOG_NO_MENU`, an entry this machine is not shown (network limit,
  menu setting), a registered machine, and a menu password (the
  password check writes its own audit rows).

**Accepted gap: SMBIOS strings can be faked.** The strings are not a
credential. Anyone who can PXE boot on a network that reaches FOG, and who
knows or guesses the strings of a model, can deploy an image of that model to
a machine they control, and so read what the image holds. Put no image on a
model that must not be handed to any machine on the boot network. A password
on the menu entry and a network limit on it narrow who can use it. The entry
is shown only while some model holds an enabled image.

A forged network address can also hide that a machine is registered. It gives
no more than faked strings from an unregistered machine give.

## Amended 2026-12-24 — a rule may name any manufacturer, and two more sources

A Capone rule (the retired plugin) names one exact DMI value and no
manufacturer. The value can be a serial number or an asset tag. The rules of
this ADR could not say that (#3584).

- A rule may have no manufacturer (`hwrManufacturerID` NULL, "Any
  manufacturer"). The rules of the machine's own manufacturer are tried
  first, as D5 says. The rules of any manufacturer are tried only when that
  gives no match, or when the manufacturer is unknown or blank. An ambiguous
  first try stays ambiguous. So no machine that matches today changes its
  model. When the second try finds nothing, the reason of the first try
  stands.
- "Any" must be asked for. A create sends 0 or null. A create that leaves the
  manufacturer out, or sends an empty string, is refused with a 400, or a 422
  on v1 and v2. An edit that leaves it out keeps the stored value.
- An edit asks for any with 0. On the unversioned routes and v1, `PUT`, `PATCH`
  and `/join` ignore a null, as they do for every field. On v2 a null means
  any, as 0 does.
- Two more sources: `sysserial` and `caseasset`. A read with a blank
  manufacturer and three blank model strings says too little to change a
  model. A host that has a model keeps it, whatever the rules of any
  manufacturer say. A host with no model gets one only when those rules name
  exactly one by its serial number or its asset tag.
- The rule form warns when the pattern of a serial number or an asset tag is a
  value that firmware ships unset (`SmbiosIdentity::PLACEHOLDERS`). Such a rule
  matches every machine with that value. The rule still saves, and the REST
  API does not check it.
- The unique key does not stop two rules with a NULL manufacturer.
  `HardwareModelRule::save()` refuses the second one with a 409. A restore
  from Recently Deleted leaves out a rule that a newer one repeats, and says
  so. Two creates at the same moment can still both land. They then name one
  model, or the machine is ambiguous and gets none.

The checks on a write do not change. A create or an edit of a rule of any
manufacturer on a model that holds images or bundles needs the full check. So
does an image or a bundle added to a model that has such a rule.

**Accepted consequence: a change elsewhere can uncover a rule of any
manufacturer.** The rename of a manufacturer, the edit of an alias, or the
delete of a rule can make the first try give no match. A rule of any
manufacturer then decides. The caller of that change needs no right on the
images or bundles of the model that the rule names. This is accepted, because
the rule already declares that its model may go to every machine with that
string, and the person who made it passed the full check. The same is true
between an exact and a wildcard rule of one manufacturer.

A check in the other direction was considered: refuse a rename, an alias edit
or a delete while a rule of any manufacturer names a model that holds images
or bundles. It lost. Once one such rule exists, a caller bounded to sites
could not rename any manufacturer.

## Context

An administrator wants to say "these 40 machines are a T580" and act on the
group, such as a firmware approval or a report. FOG has the SMBIOS strings
of a host in the `inventory` row (`iSysman`, `iSysproduct`, `iSysversion`,
`iMbproductname`). It has no name for a kind of machine. The strings are free
text. A vendor spells its own name in several ways, and a product string can
hold a model code, a marketing name, or a family.

## Decisions

- **D1. Four tables.** `hardwareModels` (the name), `hardwareManufacturers`
  (the vendor name), `hardwareManufacturerAliases` (other spellings of a
  vendor name) and `hardwareModelRules` (one literal pattern that names one
  model). Named schema step `gh2651-hardware-models`.
- **D2. The host holds one model.** `hosts.hostHardwareModelID` is NULL for no
  model. `hosts.hostHardwareModelManual` is 1 when a person chose the model,
  or chose none. Inventory never writes a host with the flag at 1. A host
  with the flag at 1 and no model means "no model, never automatic". The
  existing Tags and Groups are not changed.
- **D3. A rule names a manufacturer.** The matcher resolves the normalized
  sysman string to a manufacturer by its name or an alias, and the rules of
  that manufacturer apply. The same product string from two vendors is two
  different machines. A rule may name any manufacturer instead. It is tried
  only when no rule of the machine's own manufacturer matches (see the
  amendment of 2026-12-24).
- **D4. Literal matching.** A rule names a source (`sysproduct`,
  `sysversion`, `mbproductname`, `sysserial` or `caseasset`), a mode (`exact`,
  `prefix`, `suffix` or `contains`) and a pattern. The pattern is a bare
  literal. There is no `LIKE`, no regular expression, and no wildcard
  character: a `%`, an `_` or a `*` is an ordinary character. The pattern, the
  alias and the compared value are normalized the same way: HTML entities
  decoded (the inventory endpoint HTML-escapes what it stores), trimmed, each
  run of white space made one space, ASCII letters in upper case. A wildcard
  mode needs at least 4 characters. The columns for source and mode are
  `varchar`, not `enum`, because an `ALTER` can invert an enum index.
- **D5. Exact beats wildcard.** If an exact rule matches, only the exact
  matches count. Otherwise the wildcard matches count. In the winning tier,
  one distinct model is a match, and two or more models are ambiguous. Two
  rules for the same model are not ambiguous. An ambiguous machine gets no
  model. This keeps the answer independent of the order of the rows.
- **D6. One guarded write.** Inventory runs
  `UPDATE hosts SET hostHardwareModelID = ? WHERE hostID = ? AND
  hostHardwareModelManual = 0 AND NOT (hostHardwareModelID <=> ?)`. A choice a
  person makes between the read and the write wins. `Host::save()` sets the
  flag to 1 when a save changes the model and the same save does not set the
  flag. So the host page and `PUT /host/{id}` with `{"hardwareModelID": 5}`
  pin the host. `{"hardwareModelID": "", "hardwareModelManual": 0}` returns
  the host to automatic. An empty string, not JSON null: the generic PUT skips
  every field whose value is null. A model id that names no model gets a 400.
- **D7. When inventory assigns.** After a successful inventory save in
  `service/inventory.php` (the FOS post) and in `InventoryFacts::report()`
  (the agent). The FOS post assigns to the host it saved, which register mode
  may have retargeted. A post that the report token gate refused never
  reaches it. A blank manufacturer with blank model strings, or a catalog with
  no rule, changes nothing. The one exception is a host with no model whose
  serial number or asset tag matches a rule of any manufacturer.
  A failure in the matcher is logged and never fails the post. One audit row,
  `host.hardwaremodel`, is written when the model changes. Editing a rule does
  not reassign hosts. A later "Apply rules now" action does (unit 1, PR B).
- **D8. The catalog is global configuration.** It has no site scope. A list
  of hosts, a count of hosts, and "Apply rules now" use the host scope of the
  caller.
- **D9. A new permission node.** `hardwaremodel` has `view`, `create`, `edit`
  and `delete`, and no role holds it after an upgrade: only a holder of `*`
  has it until an administrator grants it. Setting the model of one host
  stays on `host.edit`.
- **D10. Four generic REST classes.** `hardwaremodel`, `hardwaremodelrule`,
  `hardwaremanufacturer` and `hardwaremanufactureralias`. Deleting a model
  deletes its rules and returns its hosts to automatic. Deleting a
  manufacturer that a rule names is refused with 409 and the count of rules.
  Its aliases go with it.

## Consequences

- **Trust.** A machine reports its own SMBIOS strings, so a machine chooses
  its own automatic model. FOS posts with a valid report token, and the agent
  posts over mTLS. Neither can choose a model for another host. A person
  with `host.edit` can pin any model to a host in their scope.
- **Unit 2 must close one gap.** A per-model firmware policy must never be
  looser than the policy a host has with no model, or must apply only to a
  host with `hostHardwareModelManual = 1`. Otherwise a machine that reports
  the strings of a permissive model gives itself the permissive policy. Unit 2
  decides which.
- **The feature stays off with no setting.** An empty catalog assigns
  nothing. A default install has no rule, so no host gets a model until an
  administrator adds a manufacturer, a model and a rule. Inventory runs only
  when FOS runs inventory (registration, an inventory task, a deploy) or the
  agent reports. With `FOG_HOST_IDENTIFY_SMBIOS` at `register`, the post may
  be retargeted to another host, and the assignment follows it.
- **A rule edit changes no host.** Hosts get the new rule at their next
  inventory, or at "Apply rules now".
- **Downstream.** FogApi keeps its own copy of the route class list. It gains
  four classes.
