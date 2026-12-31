# 39. A booting machine is identified by its MAC first and its firmware second, and the firmware ships in log mode

Date: 2026-09-02
Status: Accepted
Issue: #198

## Context

FOG keys a host on its MAC address. That fails wherever the MAC is not the
machine's own: a USB NIC shared around a bench during imaging, a docking
station, a laptop line with no onboard Ethernet at all. Several physical
machines then present one MAC and the database can only see one host.

Issue #198 has been open since 2018. One attempt shipped: `getHostItem()`
resolved the SMBIOS UUID before the MAC and took the first hit. MSI boards
that all report `FFFFFFFF-FFFF-FFFF-FFFF-FFFFFFFFFFFF` re-identified every
one of them as the same host, and the code was commented out wholesale,
where it stayed for seven years. Everything proposed since (a hash of
several fields, the disk serial through a custom iPXE, an admin-chosen
identifier per site) was rejected on the thread for a stated reason and
none was built.

Three facts settled the shape of what is built now.

- iPXE exposes the UUID, system serial, board serial and chassis asset tag
  as named settings (`${uuid}`, `${serial}`, `${board-serial}`, `${asset}`)
  with no iPXE change. FOS already stores the same four from dmidecode.
- The deploy path hands FOS the host's **stored** primary MAC on the kernel
  line (`IpxeBootMenu`, the `mac=` argument), so resolving the host once at
  iPXE boot is enough. FOS and the FOG client need no change.
- Fleet data reported on the thread in June 2026: the board serial is unique
  on Asus, HP, Lenovo and Surface hardware and `none` on VMware and QEMU;
  placeholders seen in the wild include `000000000`, `To Be Set By OEM`,
  `Enter Serial`; one laptop line's UUIDs share a fixed prefix; a Dell
  detachable stores its system serial in the board-serial field wrapped in
  slashes. The vendors are not consistent and no lab can enumerate them.

## Decision

**The MAC stays the identity. Firmware can override it only when it is
sure, and only when told to.**

1. **The boot script sends all four fields** with every `boot.php` request,
   alongside the MAC list it always sent.
2. **`SmbiosIdentity::pick()` decides, and it never guesses.** Each field
   scores one point, compared per field, on canonicalized values. A value
   that is empty, a known firmware placeholder, or one character repeated
   scores nothing. The winner must hold the top score alone; a tie is "no
   opinion". The asset tag, the only field a person sets, breaks ties and
   cannot win by itself. The class is pure so the rules are testable with
   arrays (`tests/smbios-host-identity.test.php`) and so the boot-menu
   render harness, which stubs everything else, can load the real thing.
3. **`FOG_HOST_IDENTIFY_SMBIOS` is a three-way switch and ships as `log`.**
   `off` ignores the values. `log` lets the MAC decide and writes one line
   to the error log whenever the firmware would have chosen differently, or
   found a host where the MAC found none. `enforce` lets a unique firmware
   match win, and still logs it. A missing row is `off`.
4. **The decision runs on the iPXE boot path only** (`IpxeBootMenu`), not
   in `getHostItem()`, the chokepoint every caller shares. Only iPXE sends
   the values in the clear; FOS's inventory POST reuses the field names for
   base64 payloads, and its check-in sends a MAC that already came from the
   resolved host. Deciding once, where the values originate, is enough.
5. **Boot fills the inventory row.** A host created in the UI, by CSV or
   over the API has no inventory row until a full FOS inventory. The boot
   path creates the row with the usable identity fields. On an existing row
   it fills an empty field only when the UUID or a serial agrees, or when the
   row holds no usable UUID or serial. It never overwrites a stored serial.
   When the two disagree, it logs the pair. A usable stored UUID or memory
   fingerprint is replaced only when a serial that both sides know is equal
   (a new mainboard, new memory). The system serial decides before the board
   serial. A placeholder never replaces a usable value. A different UUID with
   no equal serial can be another computer on a shared adapter, so nothing is
   stored and one line is logged (#4585). The next FOS inventory with a task
   token is the authority, and it brings the new values, also a placeholder.
   An inventory without a token is accepted only when the UUID or a serial
   agrees, or when the row holds no usable UUID or serial. An accepted one
   replaces the values, as one with a token does. A storage node sends the
   UUID and the serials that agree as proof, and the main server checks the
   rule again. Every UUID is validated on every write (Aisle 019).
6. **The four columns get indexes** (schema step 413). The lookup runs on
   every boot request and `inventory` had none.
7. **Registration asks the firmware too** (added 2026-09-02). FOS already
   sends the UUID with every registration and now sends all four fields.
   `Registration::regExists()` resolves them through the same rule under
   the same setting. A known MAC still wins and still refuses, in every
   mode. When the MAC finds nothing and the firmware finds exactly one
   host, `log` writes the line and registers a new host as before, and
   `enforce` adds the machine's MACs to that host and answers "already
   registered", the same answer a known MAC gets: the machine is that
   host with a new NIC. `SmbiosIdentity::registrationAction()` holds the
   gating so it is provable with three integers.
8. **MACs that tie between hosts are settled by the firmware, or by a
   person** (added 2026-12-30, #4506). The network card of a laptop is the
   primary MAC of one host, and the card of its dock is the primary MAC of
   another. Each host then has one MAC, so the MACs name no host. Boot and
   registration used to stop there, in every mode. The agent enrollment read
   it as an unknown computer, or took the host of the firmware.

   Two hosts can also have only an additional MAC each, for example two
   shared adapters. That used to read as no host at boot, and registration
   answered with the host of the first MAC. It is a tie too.

   `HostManager::getHostByMacAddresses()` throws `MacTie` for this, and
   `HostManager::settleMacTie()` decides. The boot menu, registration and the
   agent enrollment call it. An agent with the directory feature has its own
   resolver, `MachineIdentity::resolve()`. It takes the firmware's host when
   the MACs tie on that host, or name it by majority. A firmware host that
   the MACs outvote is a conflict. The MACs of several hosts never decide
   there without the firmware.

   - `log`: a unique match on one of the tied hosts is the answer. The MACs
     give no answer here that the firmware could overrule. A match on another
     host is no answer.
   - `enforce` and `register`: a unique match wins, as in decision 3. At
     registration that host also gets the free MACs, as in decision 7, when no
     host has the first MAC of the list and the tie is of additional MACs only.
   - `off`: the firmware is not read, so there is no answer.
   - In every mode, a match whose stored serial contradicts the reported one
     is no answer. A copied UUID names a host that the computer is not. This
     rule is for a tie only: decision 3 does not change.
   - A pending host never settles a tie, in both resolvers: anybody can make
     one through the public enrollment, with a serial of their choice. One
     case is not a tie, as before #4506: for an agent with the directory
     feature, a MAC host whose stored serial proves that it is another machine
     does not count (`MachineIdentity::sharedAdapter()`). When no other MAC
     host is left, a pending host that the firmware names is the answer.
   - A tie that nothing settles needs a person. For an agent enrollment, the
     admin selects one of the tied hosts when they approve the request (#4510).
     The server works out the tie again from the stored identity, under locks,
     and stores no list of hosts. An agent with the directory feature cannot
     be approved this way: its MACs must name one host first.
   - A failed read is no answer, and the log line says so. That includes a
     failed read of the MACs: it is never a majority for one host.

   A computer can also be a new one that uses shared adapters. This is for a
   tie of additional MACs only, with no answer that counts. A pending MAC of a
   host is not free.

   - In `register`, the computer is proven new when no host matches the
     firmware and the reported serial contradicts every tied host. A tied host
     with no usable serial proves nothing. Boot shows the menu of an
     unregistered computer. Registration makes a new host, as for one shared
     adapter (forum 18319), and stores the firmware with it.

     Before #4506, a serial that contradicted only the host of the first MAC
     was enough. So a computer that `register` took as new is now refused when
     another tied host has no stored serial. An administrator then runs an
     inventory on that host, which stores its serial, or removes the MAC of the
     shared adapter from it. The computer can then register.
   - Without that proof, registration makes a new host only when no host has
     the first MAC of the list. FOS sends its interfaces in the order of the
     kernel. When a tied host has the first MAC, registration refuses: the
     computer can be that host with a new network card, and it would then have
     two records.
   - Without that proof, boot shows the menu when any MAC of the list is free.
     Boot makes no host, so the order does not matter.

   The new host gets the free MACs, or a generated MAC when there is none. The
   other MACs stay with their hosts.

   The agent does not have this rule: it waits for a person.

   With no answer, a person corrects the MACs. Boot shows a message for 15
   seconds, with no menu, no task and no host name, and then leaves by the
   exit type of the server: a computer that boots from the network first must
   still reach its own disk. Registration refuses. The agent gets a pending
   request with the reason `identity-conflict`, which no token, deploy window
   or peer approves. One log line names the tied hosts and what decided.

   For the agent, a firmware match outside the tie is a conflict in every
   mode, and the request is stored with no host. Where one MAC host and one
   firmware host differ, with no tie, the request still names the firmware's
   host. There is one exception, and it is also the only case where `log`
   accepts a host outside the tie: when the serials prove that every tied
   host is another machine, the firmware's host is the answer (shared
   adapters, forum 18319).

   The decision is still not in `getHostItem()`, for the reason in decision 4.
   Each caller passes the values that it already decodes. Every other caller
   gets what it got before: an exception when a tied host has its primary MAC
   among them, and no host when they match by additional MACs only. The three
   callers above, and the FOS inventory post (decision 9), ask for both as a
   `MacTie` (`$anyTie`). `HostReplace` catches the first one: its MACs are good, and its own check then names the MAC that
   another host has. The FOG Client must not get the second one: it goes on
   by its host name, and an exception would stop it from reporting a new
   adapter. A failed read while the MACs are counted is an exception for every
   caller.

   U-Boot needs no answer for a tie. Its `wget` sends one MAC, `${ethaddr}`,
   and `hmMAC` is unique, so one MAC never names two hosts.
9. **The inventory after a registration finds the host of the registration**
   (added 2026-12-30, #4522). FOS posts it with the MACs of the computer, not
   with the MAC of the host. So a new computer with a generated MAC was
   refused. `service/inventory.php` now decides the host first, in one place:

   - The MACs name one host: that host. In `register`, when the reported serial
     contradicts that host, the firmware decides (forum 18319).
   - The MACs tie: `settleMacTie()`, as at registration.
   - No host has a MAC: the firmware decides, in `enforce` and `register` only.

   The firmware decides only with a unique match on a host that is not pending
   and whose stored serial does not contradict the reported one. Else nothing
   is written.

   The maintenance check, the report token and the registration window then run
   on that host only. Before, on a serial clash, those checks ran on the owner
   of the MAC, and the inventory was then written to the other host. So a new
   computer on the adapter of an old host was refused, and the adapter of a
   fresh host opened an old one. A token of the owner of the adapter is no
   proof for the other host. A failed read of the data that decides the host,
   the task or the window refuses the post. In the window, a post without a
   token must also be from the same computer (decision 5, #4585).

## Why log mode first

The 2018 attempt failed on hardware nobody had tested. The thread's own
survey, five to six thousand machines by one user, is still in progress.
There is no lab that enumerates what vendors write into SMBIOS; the fleet
is the lab. `log` mode turns every FOG 1.6 install into a reporter: the
error log names each machine where firmware and MAC disagree, and each
field where iPXE and dmidecode read different bytes. A site flips to
`enforce` when its own log says the firmware is trustworthy, and back to
`off` with one setting if it is not. That is the difference between a
toggle and a revert.

## Alternatives rejected

- **Enforce by default.** What was shipped and reverted before. The guard
  is far stronger now, but the vendor data is not in yet.
- **A hash of several fields.** Rejected on the thread in 2019: identical
  or blank fields across a batch hash to one value. Per-field scoring with
  placeholders dropped is the same idea without that failure.
- **Require two matching fields.** Would exclude every VM: VMware and QEMU
  report `none` for the board serial and often a placeholder system
  serial, leaving the UUID alone. A single usable field wins when it is
  the only candidate; the tie rule handles the rest.
- **Decide in `getHostItem()`.** The chokepoint is shared with FOS and the
  client, whose requests carry the same field names with different
  contents. It would run a wasted query per inventory POST that could not
  change the answer.
- **Refuse, but do not attach, at registration in enforce mode.** Safer by
  one step, and it leaves the administrator adding the new MAC to the old
  host by hand, which is the exact chore the identity exists to remove. The
  attach happens only in enforce, only when no host owns the MAC, and is
  audited under `host.register`.
- **Let a MAC-less machine register.** The bench case, one USB NIC shared
  across many machines, is detectable now but not registrable: a host must
  own a unique primary MAC. That is a change to the hosts table's
  uniqueness rule and to everything that assumes a MAC, and it is its own
  decision.
- **Overwrite serials at boot.** Would hide the iPXE-versus-dmidecode
  disagreements that log mode exists to surface, by ping-ponging the value
  between the two writers.

## Consequences

- A CSV-imported host becomes firmware-findable after its first PXE boot,
  not its first image.
- A machine whose NIC was replaced keeps its host record on re-registration
  under `enforce`, instead of becoming a duplicate.
- The error log gains two new line shapes, both prefixed `FOG host
  identity`. Decision 8 adds a third. Documentation for the setting should
  point administrators at them.
- `HostManager::getHostByUuidAndSerial()` keeps its signature (gaining an
  optional asset tag) and now works. Its only historical caller was a
  comment.
- SMBIOS values from an unauthenticated `boot.php` POST are written to
  inventory, as the UUID already was. They are canonicalized and limited to
  printable ASCII within the column; the Inventory report escapes on
  output. A crafted POST can fill an empty serial on a host it knows the
  MAC of only when the row holds no usable UUID or serial, or when the POST
  also carries a UUID or serial that agrees. It cannot overwrite a serial
  FOS stored.
