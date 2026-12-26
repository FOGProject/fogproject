# The main server asks a node to switch a share that root marked

## Status

accepted, 2026-12-25, on the maintainer's approval of the design for #3808.
Written for #3818. It builds on ADR 0053 (as amended on the same day),
ADR 0059, ADR 0062 and ADR 0063.

## Context

`bin/fog-share` shares a folder of a storage node with Windows and Linux
clients (#3808). Root runs it on the node. An administrator who wants to turn a
share off, or on again, has to sign in to each node.

"On" opens files to the network. So a web page for this is a write path into a
system service, and ADR 0053 names the usual way to build one, a root helper
that the web server starts, as attack surface that FOG does not want.

FOG already has a trust between its own servers. A storage node signs its
reports with a key that an administrator approved (ADR 0059), and it runs work
that the main server records, such as Storage Sync. A node reads no secret and
writes nothing to the database itself (ADR 0062, ADR 0063).

## Decision

**The web page records a wish. The root service of the node reads the wish and
acts on it, only for a share that root marked on that node.**

- **D1. Root on the node decides what the page can switch.** Only a share that
  was added with `fog-share add ... --web` is reported and can be switched. The
  page cannot make, change, remove or mark a share.
- **D2. The web server runs nothing.** It writes one row of the table
  `nodeShares`: the share, on or off, and the `rev` that the page showed. This
  holds for the main server's own shares too: its FOGScheduler acts on the row.
- **D3. The node asks, and the answer is only a hint.** The node sends its full
  list with the signed operation `shares` of `service/nodereport.php`. The
  answer holds a name, on or off, and a `rev`. The node looks the name up in
  its own list and drops a wish that does not fit a marked share there. The
  name and the `rev` of the command come from its own list. No path, no option
  and no other value crosses from the main server. An answer with more wishes
  than the node has shares in its list is ignored whole.
- **D4. A wish ends.** It ends when the reported `rev` is not the one that the
  page showed, when the share has the state, or when the node could not do it.
  A wish for "on" also ends after 24 hours, so that a node that was away does
  not open a folder that nobody waits for. A wish for "off" stays, unless the
  records of the machine change (D7). "Off" wins over an "on" that has not
  started: the node does every "off" first, and it asks the main server again
  before each "on".
- **D5. Doubt never turns a share on.** The node does nothing when there is no
  key, no answer, a refused report, a list with a wrong form, or a script that
  another user than root can write. An "on" that takes too long is turned off
  again. When that fails too, the page shows the share as on, with the error.
  Before each `list`, the node looks at the lock of `fog-share`. While another
  process holds it, the node runs nothing and reports nothing, and the next
  pass tries again. An "on" can outlive a worker that was killed, and `list`
  says off until it ends. A report then would end a newer wish for "off". A
  lock that is held for more than an hour gives one log line an hour.
- **D6. The permission is `nodeshare.switch`, a node of its own.** No schema
  step grants it. A role with `storagenode.*` does not get it on upgrade. The
  user also needs `storagenode.view`, and **every node record of the machine**
  in the scope of the user. Each wish goes to the audit log, in one transaction
  with the wish: when the audit row cannot be stored, nothing is asked for.
- **D7. Every record of the machine counts, not only the one with the shares.**
  The shares are stored under one record, and which one follows the addresses
  of the records. A user who can edit one record could give it the address of
  another machine. Two records are one machine when they have the same node key
  or the same address, and all addresses of the main server count as one.
  Disabled records count too. A user who does not have all of them in scope
  sees the shares without buttons, and a query that fails refuses.
  Each report stores which records were the machine. When they are others now,
  nobody can switch a share until the next report, and a report from other
  records ends every wish. So a user cannot move the address of a record away,
  ask, and move it back. This holds for every way to change an address or a
  key, because it compares the records and does not watch who writes them.

## The trust and its limits

- **The main server may turn on or off a share that root marked on the node.**
  This is new power for the main server. Root on the node gives it with the
  mark, one share at a time.
- **A compromised main server can switch every marked share** of every node. It
  cannot share another folder, make a share writable, or change who can open
  it. Its text goes to the log of the node as one line of limited length.
- **A stolen node key can report false shares and errors for its own records.**
  The page then shows them. The key turns nothing on: the main server sends
  nothing to a node, and only root on a node runs the script.
- **This adds no protection against a compromised web user on the node
  itself.** The worker runs `bin/fog-share` in the program folder of FOG. It
  does not take that path from the setting `FOG_git_path`, and it refuses a
  script that is a link, that root does not own, or that others can write. But
  the root services of FOG load PHP files from the web folder, and that is as
  true for this worker as for the others.
- **The settings of the main server say where a node reports.** The worker uses
  `FOG_WEB_HOST` and `FOG_WEB_ROOT`, as every report of a node does, and the
  connection checks the pinned key of the main server (ADR 0059). Somebody who
  can change these settings has the main server already.
- **FOG itself does not limit storage nodes to a site.** Its site scope covers
  hosts, users, groups and user groups. So D7 limits a user only when a plugin
  narrows the storage nodes. Without one, a user with `nodeshare.switch` and
  `storagenode.view` can switch the marked shares of every node.
- **A compromised main server can still write to the log of a node.** Each
  answer can log one line for each wrong wish, at most one for each marked
  share, so 100 lines of 1000 characters. This is accepted.
- **An "on" of a killed worker can wait for the lock of `fog-share`, for 30
  seconds at most.** It does not hold the lock yet. When a new worker starts in
  that time and looks between two holders, it can report off, and the "on" runs
  after that. This is accepted, because the next worker starts about a minute
  later.

## Consequences

- The wish takes effect at the next pass of FOGScheduler, in about a minute.
  The page says that it waits for the node.
- When the main server does not take the report, nothing changes on the node.
- The main server looks up the names of all node records for each report with a
  share, for the Shares tab and for each switch. An IP address costs nothing. A
  name that does not resolve makes these slow, and a name that resolves only at
  times ends wishes.
- `nodeShares` has the class `work`. The rows go with the node, and Recently
  Deleted does not bring them back, so a restored node has no old wish.
- The database user of the nodes (`fogstorage`) has no right on the table, and
  there is no view of it.
- The text of a failure on the page is short and names no file. The full output
  is in the log of FOGScheduler on the node, because it can name a private file.

## Alternatives considered

- **A root command that the web server starts through sudo.** It works for the
  main server only, and a compromised web user could then open any folder that
  the command accepts.
- **The main server signs in to the node over SSH.** It needs a root credential
  for each node on the main server.
- **An action of `storagenode`.** A role with `storagenode.*` would get it on
  upgrade, without a decision of an administrator.
- **The page makes and removes shares too.** Then a path goes from the web page
  to root on the node. ADR 0036 lets a web page name a fixed verb and an
  allowlisted token, never a path.
