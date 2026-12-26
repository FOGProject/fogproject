# FOG reports on its own job and does not manage other systems

## Status

accepted, 2026-12-10

## Amended 2026-12-25 — a root command on the server is inside the line

#3808 asks for a way to share a folder of a storage node, for example one that
Storage Sync copies, with Windows and Linux clients. `bin/fog-share.sh` does
that. It adds and removes SMB and NFS shares. They are read-only, except an SMB
share that root makes writable for named users with `--writable` (#3831).

- **A root helper that the administrator runs on the server is inside the
  line.** The installer already writes FOG's own NFS exports. The helper keeps
  the same limits: it writes only files of its own and one marked include line
  in `smb.conf`. It installs no package, makes no Samba account, and does not
  change the firewall or SELinux.
- **A web page that changes a system service is still outside the line.** It
  needs a root helper that the web server can start, which is the attack
  surface that this record names. A contributed page is judged by
  [ADR 0036](0036-the-web-tier-changes-pki-through-a-fixed-verb-set.md): the
  web tier names a fixed verb and an allowlisted token, never a path. This
  helper takes a path, so the web server must never get to run it as it is.
- **A web page may record a wish for a share that root marked** (#3818,
  [ADR 0068](0068-the-main-server-asks-a-node-to-switch-a-share-that-root-marked.md)).
  Root marks a share on the node with `--web`. The storage node page then
  records "on" or "off" for it, and nothing else. The node's own root service
  reads the wish and acts on it. The web server still runs nothing, so the
  point above holds.

## Context

FOG is a network imaging system. A host boots over PXE, FOS captures or
deploys an image, and an administrator drives it from a web front end. The
goal is fewer touches per machine. School deployments made a few post-deploy
tasks part of that goal: AD join, printers, and snapins. Those stay small and
under FOG's control.

Feature requests now ask FOG to take over other systems. Examples from
December 2026:

- #2673: manage the server's interfaces, routes, DNS priority, firewall, NAT,
  and uplink failover from the web UI and the installer.
- #2674: a graphical installer that runs over X11, Wayland, or VNC.
- Active scans of the network: SNMP polls of switches and discovery of
  devices that FOG does not image.

Each request looks small on its own. The cost is not small:

- **The learning curve moves. It does not go away.** An administrator who
  cannot configure NetworkManager also cannot debug FOG's wrapper around
  NetworkManager. They now have two layers to learn, and the bug report comes
  to FOG.
- **FOG inherits the other system's life cycle.** That means its security
  model, its version drift, and its differences per distribution. It also
  means the tests, the documentation, and the bug reports for every
  combination.
- **A write path into another system needs privilege.** A web UI that
  changes routes or firewall rules needs a root helper that the web server can
  drive. That is a large attack surface. A bad apply can also cut the
  administrator off from the server.
- **FOG has a small team.** Every feature is maintained for as long as it
  ships.
- **Each yes becomes the precedent for the next ask.** Without a written line,
  every request reopens the same argument.

## Decision

**FOG shows the state of its own job. It does not manage systems that it does
not own.**

| In scope | Out of scope |
|---|---|
| PXE boot, capture, deploy, and multicast | Management of the host network stack: interfaces, routes, DNS priority, firewall, NAT, failover |
| The post-deploy touches that remove a visit to the machine: AD join, printers, snapins | Active discovery or inventory of network infrastructure: SNMP polls, switch queries, scans for devices FOG does not image |
| The services that PXE boot needs, configured on the FOG server by the installer: DHCP, TFTP, NFS, the web server | A second front end for a tool that already has one, for example a graphical installer |
| A read-only view of state that explains an imaging result: which node, which interface, which switch port the host's own link reports over LLDP (#2477), did the task succeed | A write path from FOG into a system it does not own |
| A REST API, so that an outside tool can feed FOG or read from it | Absorbing that outside tool, its OS matrix, and its bug reports |

The test for a new request has two questions:

1. Does it help FOG boot, image, or finish a machine with fewer touches?
2. Does FOG only read the other system, or does it write to it?

A request that fails the first question is out of scope. A request that
passes the first question and writes to a system FOG does not own is out of
scope too. The outside tool integrates through the API.

## Consequences

- A request outside this line is closed as not planned, with a link to this
  record. The reply names the existing tool that already does the job, where
  one exists, and says what would change the answer.
- This record limits scope, not feature requests. A request inside the line is
  welcome. `CONTRIBUTING.md` says how a request is decided, including one that
  extends a feature that just shipped.
- A feature that already shipped stays. A shipped visibility feature stays
  read-only. It does not gain a write path into the system that it reads.
- A bug in an in-scope area is always welcome. When the installer cannot reach
  a download, for example, that gets a clear error message. FOG does not
  repair the server's routes.
- `CONTRIBUTING.md` carries the short form under "What FOG is not", and the
  feature request template links to it.

## Alternatives considered

- **Decide each request on its own merits.** This is what happened before this
  record. Every request needed a full argument, and each yes became the
  precedent for the next one.
- **Accept integrations as plugins.** A plugin still needs privilege for a
  write path, and users still report its bugs to FOG. Plugins stay a good
  home for features inside the line. They do not move the line.
