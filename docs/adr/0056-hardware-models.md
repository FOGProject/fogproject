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
  no match, blank strings, an image that is not one of the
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
  manufacturer"). It matches whatever the manufacturer of the machine is,
  and also when that is unknown or blank. Until #3829 such a rule was tried
  only when no rule of the machine's own manufacturer matched. Now its place
  in the list decides (see the amendment of 2026-12-25).
- "Any" must be asked for. A create sends 0 or null. A create that leaves the
  manufacturer out, or sends an empty string, is refused with a 400, or a 422
  on v1 and v2. An edit that leaves it out keeps the stored value.
- An edit asks for any with 0. On the unversioned routes and v1, `PUT`, `PATCH`
  and `/join` ignore a null, as they do for every field. On v2 a null means
  any, as 0 does.
- Two more sources: `sysserial` and `caseasset`. A read with a blank
  manufacturer and three blank model strings says too little to change a
  model. A host that has a model keeps it, whatever the rules of any
  manufacturer say. A host with no model gets the model of the first one that
  matches its serial number or its asset tag.
- The rule form warns when the pattern of a serial number or an asset tag is a
  value that firmware ships unset (`SmbiosIdentity::PLACEHOLDERS`). Such a rule
  matches every machine with that value. The rule still saves, and the REST
  API does not check it.
- The unique key does not stop two rules with a NULL manufacturer.
  `HardwareModelRule::save()` refuses the second one with a 409. A restore
  from Recently Deleted leaves out a rule that a newer one repeats, and says
  so. Two creates at the same moment can still both land. The one that is
  higher in the list decides.

The checks on a write do not change. A create or an edit of a rule of any
manufacturer on a model that holds images or bundles needs the full check. So
does an image or a bundle added to a model that has such a rule.

**Accepted consequence: a change elsewhere can uncover a rule of any
manufacturer.** The rename of a manufacturer, the edit of an alias, or the
delete of a rule can make a rule match no more. A rule below it in the list
then decides. The caller of that change needs no right on the
images or bundles of the model that the rule names. This is accepted, because
the rule already declares that its model may go to every machine with that
string, and the person who made it passed the full check.

A check in the other direction was considered: refuse a rename, an alias edit
or a delete while a rule of any manufacturer names a model that holds images
or bundles. It lost. Once one such rule exists, a caller bounded to sites
could not rename any manufacturer.

## Amended 2026-12-25 — the user orders the rules, and the first match wins

The maintainer asked for this (#3829): the user puts the rules in order, and
FOG stops at the first match. It replaces D5 and the second try of the rules
of any manufacturer.

- **One list for all models.** Two rules that compete belong to two models, so
  an order inside one model could not decide between them. FOG does not rank
  rules: not Equals before the other modes, and not a named manufacturer
  before any manufacturer. A machine that two rules match gets the model of
  the higher one, so no machine is ambiguous any more.
- **Storage.** `hardwareModelRules.hwrOrder`, NULL by default. The order is the
  rows with a number, by number, then the rows with NULL, then `hwrID`.
  NULL is the default because `gh3584-retire-capone` inserts rules with SQL
  before the column exists. A write through the page or REST numbers the
  whole list 1, 2, 3 in one transaction that locks it.
- **The upgrade.** The step `gh3829-hardware-rule-order` numbers the rules that
  exist, once, in the order that FOG used before: a named manufacturer before
  any manufacturer, then Equals before the other modes, then `hwrID`. So every
  machine that gets a model before the upgrade gets the same model after it.
  **One thing changes:** a machine that matched two models at one level got
  no model before, and gets the first of them now, at its next inventory or at
  "Apply rules now". When the model holds an image, that machine can also
  deploy the image with no login. "Update Approved Firmware" from the PXE
  menu refused an unregistered machine of that kind, and now uses the
  firmware policy of the first model.
- **New and restored rules go to the end.** Every other rule then still wins
  over them.
- **An order is refused when it is not the list of now.** Save order sends
  the id of every rule. When somebody added or removed a rule since the page
  was opened, the answer is 409 and nothing is written. Two people who order
  the same rules at the same time do not get a 409: the last one wins.
- **Who may change the order.** `hardwaremodel.edit`, also for a REST create
  that puts the new rule before the end. A new order can also
  widen what a model matches: a rule that now stands before a rule of another
  model, which it stood after, can take machines from it. So the model of each
  such rule must pass the check that a create and an edit of a rule have. The
  check looks at the order only, not at whether the two rules can match one
  machine.
- **REST.** `order` is a field of `hardwaremodelrule`. A write puts the rule at
  that place and moves the others down, with the same check.

Two other designs were considered. A number for each rule that the user types
makes ties, and FOG would need its own rule to break them. An order for each
model cannot say which of two models wins.

## Amended 2026-12-25 — a rule can have several conditions

The maintainer asked for this (#3828): the product is "OptiPlex 7090" **and**
the asset tag starts with "SALE". A rule has 1 to 5 conditions, and it matches
when all of them match (AND). The rules stay alternatives of each other (OR).

- **The order still decides.** The number and the modes of the conditions give a
  rule no priority. A rule with two conditions below a rule with one of them
  never wins, so the user must put it above.
- **Storage.** The first condition stays in `hwrSource`, `hwrMode` and
  `hwrPattern`. The others are a JSON list of `{source, mode, pattern}` in
  `hwrConditions`, NULL for none. `hwrConditionsKey` is the SHA-256 of that text,
  '' for none, and the last column of the unique key `hwrRule`. It has a default
  because `gh3584-retire-capone` inserts rules with SQL that does not name it,
  and the column can be there already when that step runs.
- **One spelling.** `HardwareModelRule::save()` normalizes the patterns, refuses
  the same condition twice, and sorts the conditions: by the order of the
  sources, then the mode, then the pattern. So A and B is the same rule as B and
  A, and the second one gets a 409. The first condition can then be another than
  the one that the user typed first.
- **A list that cannot be read never matches.** The rule must not fall back to its
  first condition, because it would then match more machines than anybody asked
  for. A NULL list with a hash is such a list too. The pages say that the rule
  matches no computer. An edit is refused until it names the other conditions
  again, or removes them with an empty list.
- **Who may change a condition.** As before: each create and edit of a rule passes
  the check of its model. A condition that goes away makes the rule match more,
  and that is an edit. A condition that is added makes it match less, and a rule
  below it can then decide. That is the accepted consequence of the amendment of
  2026-12-24.
- **REST.** `conditions` is the list after the first condition, or null. A client
  that reads only `source`, `mode` and `pattern` sees the first condition only,
  and so takes the rule for a wider one than it is.

A table of its own for the conditions was considered. It makes each read of the
catalog a join, and a unique key cannot span the rows of one rule, so it could
not refuse the same rule twice. What the JSON list costs: SQL cannot search in
the conditions after the first. Nothing does that today.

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
  model; one or more since the amendment of 2026-12-25). Named schema step
  `gh2651-hardware-models`.
- **D2. The host holds one model.** `hosts.hostHardwareModelID` is NULL for no
  model. `hosts.hostHardwareModelManual` is 1 when a person chose the model,
  or chose none. Inventory never writes a host with the flag at 1. A host
  with the flag at 1 and no model means "no model, never automatic". The
  existing Tags and Groups are not changed.
- **D3. A rule names a manufacturer.** The matcher resolves the normalized
  sysman string to a manufacturer by its name or an alias, and the rules of
  that manufacturer apply. The same product string from two vendors is two
  different machines. A rule may name any manufacturer instead (see the
  amendment of 2026-12-24).
- **D4. Literal matching.** A condition of a rule names a source (`sysproduct`,
  `sysversion`, `mbproductname`, `sysserial` or `caseasset`), a mode (`exact`,
  `prefix`, `suffix` or `contains`) and a pattern. The pattern is a bare
  literal. There is no `LIKE`, no regular expression, and no wildcard
  character: a `%`, an `_` or a `*` is an ordinary character. The pattern, the
  alias and the compared value are normalized the same way: HTML entities
  decoded (the inventory endpoint HTML-escapes what it stores), trimmed, each
  run of white space made one space, ASCII letters in upper case. A wildcard
  mode needs at least 4 characters. The columns for source and mode are
  `varchar`, not `enum`, because an `ALTER` can invert an enum index.
- **D5. Exact beats wildcard.** Replaced by the amendment of 2026-12-25: the
  first match in the user's order wins. Until then an exact match won over a
  wildcard match, and a machine that matched two models at the same level got
  none.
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
