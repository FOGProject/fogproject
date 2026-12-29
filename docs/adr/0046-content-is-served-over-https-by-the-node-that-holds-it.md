# Content is served over HTTPS by the node that holds it

## Status

accepted, 2026-12-06

## Amended 2026-12-08

This narrows "FOS gets the token and the node pin from `hostinfo.php`" below
(the fos follow-up to fos#252). FOS unsets the kernel-line content values, so
the server's strip in `BootMenuBase::stripContentArgs()` is hygiene, not the
boundary. A content 401, on the manifest or on a staged file, gets one
`hostinfo.php` re-fetch per boot.

The per-task token also reads the node's post-init and post-download script
trees while the task is live (#2545): `op=scripts` lists a tree and
`op=script` sends one file of it. Tom approved this scope on 2026-12-08. A
401 on a script request fails the task with no `hostinfo.php` re-fetch. The
re-fetch above applies to the image manifest and the staged image files
only. Scripts have no generation, so a stale token is the only cause of that
401, and a re-fetch cannot fix a canceled task. The integrity source for the
scripts is the node: FOS checks each file against the size and sha256 that
the node's listing reports, over the channel pinned to the node's key. No
digest named by the server covers the scripts, so the node is trusted for
their content, as NFS trusts it today. Tom accepted this on 2026-12-08. A
digest named by the server is deferred.

## Amended 2026-12-15

This amends step 5 (#2874). Reading the code showed that step 5 assumed things
the code does not do.

| Step 5 assumed | The code |
|---|---|
| The content service can serve a snapin. | It serves images only. |
| A node is a candidate only with a verified copy. | Only images have per-node verification. Snapins reach a node by the FTP push, with no per-node state. |
| The WinGet and firmware caches move when Storage Sync carries them. | Neither cache is a Sync item. Both exist only on the main server. |
| The agent uses the firmware cache. | FOS uses it. The agent has no firmware download code. |
| Each token is random and stored as a hash. | The desired-state revision is a digest of the state. A random token made on each build moves the revision on every poll. |

Step 5 therefore splits into three slices (#2874): 5a snapins from the node,
5b the WinGet cache on nodes, 5c the firmware cache on nodes. Slice 5a
decides:

- **The token is deterministic.** It is an HMAC-SHA256 of the snapin task, the
  host and the snapin, keyed with the `FOG_AGENT_CONTENT_SECRET` setting. The
  node accepts it while that snapin task is queued or in progress. Canceling
  or finishing the task revokes it. The node never makes the secret.
- **A node has no per-node snapin verification.** The sha512 in the desired
  state is the check. A node copy that does not match costs one LAN download.
  The agent then falls back to the main server. This amends "a verified copy
  only" for snapins.
- **The lowest node id wins**, among the nodes that serve HTTPS and hold a
  valid pin. Load is not used: a pick that changes between polls moves the
  revision.
- **The main server's own node is never offered.** The fallback is the same
  machine, so the node gains nothing.
- **PHP streams the snapin.** `service/content.php` sends the file itself.
  Images keep the web server's internal redirect. No installer or web server
  change is needed for snapins.

An agent that does not declare the poll feature `snapin-node-v1` gets no
`source` block and keeps the main server route.

### Slice 5b: the WinGet cache on nodes

Slice 5b amends "Caches are replicated to nodes like any other content" and
step 5 for the WinGet cache. Tom approved the access changes on 2026-12-15.

- **A node pull, not a Sync item.** The cache reaches nodes through
  `SoftwareCache::mirror()`, a pass of `FOGAgentReleaseSync` on the node. The
  Sync item (#2336) is not used. The node cannot learn which files it needs
  from a Sync item: the manifests are not served and the store has no index.
  The node reads `scManifestPath` and `scManifestSHA256` from `softwareCache`,
  fetches the manifest from the Microsoft CDN, and keeps it only when it
  hashes to the recorded value. It then downloads each installer from the main
  server's public store and keeps it only when it hashes to `InstallerSha256`.
- **Plain HTTP, and the hash is the check.** winget does not trust the FOG CA,
  so the node URL is `http://`, like the main server's. The installer is public
  content, and winget refuses a file that does not match `InstallerSha256`.
- **"A verified copy only" holds for this cache through a holdings row.**
  winget reads one manifest and never falls back. So a node is named only
  when `softwareCacheNodes` has a `held` row for that entry, with the SHA-256
  of the current manifest, checked within three sync intervals. The node
  writes `held` only after every installer is in its store and its own web
  server served one back whole. The new table is written as the storage node
  database user, which now has INSERT and UPDATE on it.
- **Network scope only.** The Location plugin has no hook for software.
- **The lowest node id wins**, among the site nodes of the host's network
  scope that are enabled, have an address and are not the main server's own
  machine. Load is not used, for the revision reason above.
- **Off by default.** `FOG_SOFTWARECACHE_NODES` is 0. Each node serving the
  cache makes one more machine serve the same public installers.
- **A storage-node install runs the node pass instead of the main server's
  passes.** The agent release pass (`_releasePass`) and the cache pass
  (`_cachePass`) no longer run there, and the master check is skipped. The
  main server is unchanged.
- **A failed read ends the pass.** The node pass and the main server's cache
  pass throw when a read of `software`, `softwareCache` or the node records
  fails. An empty list from a failed read would prune every cached file.

An older node writes no row, so it is never named, and the host keeps the main
server URL.

## Context

FOG moves image files four ways today, and each way has its own transport.

| Who reads the files | Transport today |
|---|---|
| FOS, on a deploy | An NFS mount of `storage=`, then `cat` of each file |
| A storage node, on replication | FTP. The master logs in to the node with the node's storage account and pushes with `lftp` |
| The agent, for a snapin | FTP from the web tier to the node, relayed through PHP |
| The agent, for a cached WinGet installer (#2236) | Plain HTTP from `softwarecache/`, served by the web server of the main server or, when `FOG_SOFTWARECACHE_NODES` is on, of a node that holds it |
| FOS, for a cached firmware file (#2465) | The main server's firmware cache or, when `FOG_FIRMWARECACHE_NODES` is on, a site node's, over pinned HTTPS |
| Another, independent FOG server | Nothing |

Each path also picks its source its own way:

| Path | Where the bytes come from |
|---|---|
| Deploy | A site node of the client's network scope (#2407), else the Location plugin's node, else the least-loaded node of the image's groups |
| Agent snapin | The Location plugin's node (`SNAPIN_NODE`), else the master of the snapin's group. Network scopes are not consulted |
| WinGet cache | A site node of the client's network scope that holds the current manifest (#2874, 5b; off by default), else the main server |
| Firmware cache | The firmware CAB files only: the lowest-id site node of the client's network scope that serves HTTPS and has a valid pin (#2874, 5c; off by default), else the main server. The metadata is always the main server's |
| Boot files | The FOS kernel and init: the least-loaded site node of the client's network scope whose bytes the master proved equal to its own, over the scheme of the boot (an https boot needs HTTPS with a valid pin and a FOG-issued certificate), else the main server (#2892, phase 2; off by default; ADR 0058) |

So a remote site that deploys locally still fetches its snapins, installers
and firmware across the WAN, unless the Location plugin happens to cover the
snapin.

These are the costs:

- **The master holds every node's FTP password.** It logs in to push. FTP
  sends the password and the bytes in the clear, unless an admin adds TLS or a
  VPN.
- **The NFS mount is a large share of FOG's setup trouble.** Export
  permissions, firewall rules, protocol versions, and stale mounts all fail in
  ways that are hard to read from a client screen.
- **A deploy does not check what it wrote.** ImageVerify (#2429) now records a
  SHA-256 manifest per file in `imageManifestFiles`. FOS never reads it.
- **Some work has no transport at all.** A portable server that is loaded
  before it is taken offline (#2497) has no way to fetch an image from another
  FOG server. Incremental replication (#2331) needs to fetch content by hash,
  and FTP has no such operation.

fos#126 asks for an HTTP stream for deploy. A 2018 proof of concept showed
that the data path is a stream already. `writeImage()` reads each file in
order through a FIFO into `zstdmt -dc | partclone.restore`. Nothing seeks. The
hard part is the small metadata files (`d1.mbr`, `d1.partitions`, and the
rest), which the resize code reads as local files.

One trap is already in the tree. `Agent\Snapins::stream()` sends an
`X-Sendfile` header. No installer configures `mod_xsendfile` or an nginx
equivalent, so nothing acts on the header. PHP then relays the whole file from
FTP in 4 KB reads. The web tier also wraps output in
`ob_start(['Initiator', 'sanitizeOutput'])`. A design that moves 150 GB images
through PHP fails on cost before it fails on anything else.

## Decision

**One read-only service serves image files over HTTPS. It runs on the node
that holds the files.** Every node runs it, the master included. It has two
operations:

- **Manifest.** For one image, it returns the current generation and each
  file's relative path, size, and SHA-256, read from `imageManifestFiles`.
- **File.** It returns one file of that image, with HTTP `Range` support.

**PHP decides, and the web server sends.** PHP checks the caller and the path,
then hands the file to the web server. On nginx this is `X-Accel-Redirect` to
an `internal` location. On Apache, the default web server on every supported
distribution, this is `X-Sendfile` through `mod_xsendfile`. No image byte
passes through PHP. Both web servers are supported, and step 1 is tested on
both. nginx needs no extra module: the installer adds the `internal` location
to the server block it already writes, beside its `softwarecache/` location.
On Apache, the installer installs and enables the module. Fedora, EPEL, Debian
and Ubuntu package it, and the installer already sets up EPEL. PHP picks the
header from the web server it runs under.

PHP does not stream the file itself. A stream holds one php-fpm worker for the
whole deploy. The installer sets `pm.max_children = 50`, and the web UI and the
agents share those workers. A 40-client deploy would lock out the UI.

**The manifest is the index, and every consumer checks it.** A consumer
fetches the manifest first. It fetches only paths the manifest names. It
checks each file's size and SHA-256. A mismatch is fatal, as fos ADR-0003
requires. An image with no manifest for its current generation is not served
by this service. Its consumer falls back to its old transport. An admin's
Verify records the manifest, and the image then becomes eligible.

**One resolver picks the node for every consumer.** Its inputs are the
host's location, the client's address, and the storage groups of the content.
Its order is the deploy order above: a site node of the client's network
scope, then the Location plugin, then load. A node is a candidate only when it
holds a verified copy of that content. With no candidate, the answer is the
master of the content's group, or the main server for a cache. Today this rule
is `BootMenuBase::scopeNode()`, and it only takes an `Image`. It becomes one
rule for any content that has storage groups, and the deploy, the snapin and
the cache paths all call it.

**The trusted channel names the hash; the bytes can come from any node.** The
server tells the consumer what to fetch over a channel the consumer already
trusts: the `service/hostinfo.php` reply for FOS (fos ADR-0023), the desired
state for the agent. That message
carries each file's hash, its URL on the chosen node, and, for private
content, a credential. The consumer checks the hash, so the node does not need
to be trusted for integrity. The WinGet cache already works this way.

- **Public content** (WinGet installers, LVFS firmware, agent releases) can
  be fetched without a credential.
- **Private content** (images, snapins) needs a credential and TLS, because a
  snapin can carry a password and an image can carry anything.

**Caches are not Storage Sync items.** Neither cache has per-node state in
Storage Sync (#2874). The WinGet cache reaches nodes by a node pass (5b). The
firmware cache needs no pass: a node fills itself on request (5c).

**Each kind of caller has its own credential, and each credential reads only
what it needs.**

| Caller | Credential | Reads |
|---|---|---|
| FOS, on a deploy | A per-task token in the `hostinfo.php` reply, never on the kernel line. The server stores only its hash | The task's image, while the task is active |
| The agent, for a snapin | A short-lived token the server puts in the desired state, next to the URL. The server stores only its hash | That one snapin file, for that host, until it expires |
| A node, on replication | The node's existing proof of identity, as in `service/nodecert.php` | The images of the node's storage groups |
| An independent FOG server | An API token (ADR 0027) with a new read permission for image transfer | The images that the token's grants name |

**The client checks the node's certificate with a pin.** `nodecert.php`
already issues each node a web certificate from the server's CA. FOS pins the
server's key with `fogpin=` (fos ADR-0020). That pin does not match a node. So
the server sends a pin for the chosen node next to its address, in the
`hostinfo.php` reply. ADR-0020's reason applies: a pin comes from wherever the
address comes from. FOS fetches that reply over TLS pinned with `fogpin=`, so
the node's pin is as trustworthy as the server. The agent trusts only the main server's certificate today, so it gets
the node's pin the same way, in the desired state next to the URL.

**FOS gets the token and the node pin from `hostinfo.php`, not the kernel
line.** fos ADR-0023 moves task data off the kernel line. The kernel line keeps
only what FOS needs before its first network call. The token, the node's URL
and the node's pin are task data. They also stay off the PXE wire, because the
reply needs the host key and travels over pinned TLS.

- `hostinfo.php` sends these values even though the kernel line does not
  carry them. This is a named exception to ADR-0023's rule that it sends a
  task variable only when the kernel line carries it.
- FOS's `writeHostInfoOverride()` accepts the new variable names, in the same
  quoted form as every other value.
- FOS masks the token wherever it prints its environment, as it masks
  `fogtoken=`.
- With no usable `hostinfo.php` reply, FOS uses the old transport. That covers
  an old server, a refused host key, a USB boot, and a hostless task, which
  has no `hostinfo.php` answer (ADR-0023).

**Consumers move one at a time. The old transports stay until each move is
proven.** A per-node setting picks the transport for that node's consumers.
Its default is the old transport. Removing NFS or FTP is a later decision, and
this ADR does not make it.

*Amended 2026-12-18 (#3043).* The default moves for new nodes. A new storage
node, and the master node a fresh install creates, start with
`serveHttps = 1`. An upgrade changes no existing node. A local master serves
over HTTPS as soon as an image is verified on it: `ContentToken::nodeConnection()`
reads the live pin of the web certificate for a node on the server's own
machine, so no stored pin is needed. A remote node still needs its stored pin.

The order:

1. **FOS deploy (fos#126).** FOS fetches the manifest and stages the metadata
   files in `/tmp` (a real tmpfs since fos ADR-0021). It then streams each
   partition file into the same pipeline as today, and hashes it while it
   streams. Node choice is unchanged: #2407, the Location plugin, and load
   pick the node, and the `hostinfo.php` reply names its URL, its pin and the
   task's token. A hostless task keeps NFS.
2. **Replication.** A node fetches its groups' manifests, then fetches the
   files that are missing or that differ, and removes the files that are not
   in the manifest. The master no longer needs node passwords for this.
3. **A pull from an independent server (#2497, ADR 0055).** This is replication pointed
   at a remote server, with an API token.
4. **Chunks (#2331).** The same service, addressed by chunk hash.
5. **The agent's snapins and caches.** The desired state names a node URL,
   a pin, and a token where the content is private. The agent falls back to
   the main server when the node does not answer, and checks the hash either
   way. The WinGet cache moves to nodes by a node pass (5b), and FOS takes
   firmware files from a node on request (5c). This changes the agent's wire protocol, so fog-agent's
   `docs/design/protocol-v1.md` changes in the same pull request.

The resolver is not a step of its own. Step 1 generalizes it. Step 5 is the
first non-image caller.

**Out of scope:** capture and any other write, and multicast. Capture still
writes to `dev/` over NFS and moves the result with SFTP. Multicast still
reads the master's local disk. Each one needs its own design.

**Trust chain (step 2).** The node checks the master's certificate against a
pin stored in the FOG database. The master writes its own pin there each
replication cycle. The node trusts it because it already trusts the database.
The node reads that database with the storage account. Register the master by
IP address. A master registered by host name stores no pin, and its nodes stay
on FTP. The master knows the node by the method of `nodecert.php`. The first
part is an HMAC keyed with `FOG_STORAGENODE_MYSQLPASS`. The second part is the
source address, which must match the named node's registered address. So the
node must also be registered by IP address. `nodecert.php` signs the
certificate type and the CSR, with no time. `content.php` signs the request
and adds a time to the MAC. So a captured request replays for 300 seconds at
most. A node reads only the images it pulls from its own group's master.

## Consequences

- A deploy checks every byte against the manifest. NFS never did this.
- A remote site gets its image, snapins, installers and firmware from the same
  local node, by the same rule. A snapin no longer holds a PHP worker for the
  length of its download.
- Snapin and cache content takes up space on every node that serves it, and
  replication carries it there.
- After step 2, the master no longer needs to hold node FTP passwords for
  replication. Replication traffic is encrypted.
- Both web server configurations change on every node, through the installer.
- TLS uses CPU on the node for each client. A modern core handles several
  deploy streams. A weak node with many clients may not. Measure this before
  the default changes. Integrity comes from the manifest, not from TLS, so a
  plain-HTTP setting per node stays possible.
- The per-task token never crosses the PXE wire. It reaches only a client
  that holds the host key, over TLS pinned to the server. A token that leaks
  anyway reads one image, read-only, while one task is active.
- A hostless deploy cannot use the service in step 1. It keeps NFS.
- An image with no manifest keeps the old transport until someone verifies
  it. This is deliberate. A transport that checks nothing on some images is
  harder to trust than one that refuses them.

## Open questions

- **Resume during a deploy.** `Range` makes a resume possible. FOS writes
  through a pipe into partclone, so a resume in the middle of a partition
  needs its own design. Step 1 does not resume: a dropped stream fails the
  task, as a failed NFS read does today.
- **Throughput against NFS and lftp.** Benchmark this on the same hardware
  before any default changes.

## Amended 2026-12-15 (5c)

This amends step 5 for the firmware cache (#2874, slice 5c). Tom approved the
trust change on 2026-12-15: a storage node is a source of firmware CAB bytes
for FOS, the host MAC goes to the node over pinned TLS, and the node reaches
`cdn.fwupd.org` and `r2.fwupd.org`. The setting is off by default. Slice 5c
decides:

- **Firmware needs no node pull and no holdings.** Every node already deploys
  `service/firmware-cache.php` and `/opt/fog/firmware`. `FirmwareCache` on the
  node fetches a CAB from the LVFS on the first request, under the same task
  and approval gate as the main server. FOS downloads each file in its own
  call, so it falls back per file. A holdings table is not needed.
- **Metadata always comes from the main server.** Only CAB files come from a
  node. FOS checks the metadata signature, then each CAB against the SHA-256
  in that metadata, so the node adds availability and no trust. A node copy of
  the metadata could roll back or freeze a signed release list.
- **The wire is two hostinfo variables.** `fwcacheurl` and `fwcachepin` are
  always sent and are empty unless every condition holds. They are set last,
  after the kernel tokens, `HOST_INFO_EXPOSE` and the `FirmwareApproval`
  fields, so no listener and no kernel argument can set them. FOS reads them
  only from `/tmp/hinfo.continue`.
- **Eligibility.** The task is a Firmware Update task, a firmware-first
  deploy or a dbx Update task (`FirmwareCache::isCacheTask()`, the rule the
  endpoint gate already uses). `FOG_FIRMWARECACHE_NODES` is 1. The node is a
  site node of the host's address, enabled, with an address, not the main
  server's own machine, with `serveHttps` 1 and a valid `tlsPin`. The lowest
  node id wins, for the revision reason above. Any error sends no node.
- **HTTPS with a pin, not plain HTTP.** The request carries the host MAC, and
  FOS can pin a node (`fog.curl --node-pin`). An empty pin refuses the node.
- **Off by default.** `FOG_FIRMWARECACHE_NODES` is 0, in the Firmware
  category. A default install sends no node. Using the node also needs the
  node's Serve images over HTTPS setting, a network scope that names the node,
  and node egress to the LVFS, directly or through the global proxy.
- **Paths around the hash check.** The metadata never comes from a node. A
  wrong or corrupt CAB fails the hash and FOS fetches it from the main
  server. A DB writer who changes a node address or pin can redirect the host
  MAC to another host, but cannot change what FOS installs. The approval check
  on the node is the same `cabRefused` as on the main server, and FOS picks
  only approved releases first.

An older FOS ignores `fwcacheurl` and `fwcachepin` and keeps using the main
server.

## Amended 2026-12-17

This amends the read-only scope above for image capture (#3028). A capture
can now write its image files to the storage node over HTTPS, with a per-task
upload token. NFS stays the default. Tom approved the trust change on
2026-12-17: a token-gated write path to a node, off by default for each node.
This slice decides:

- **A separate token.** `UploadToken::forTask()` mints it, after
  `ContentToken::forTask()` and before `ReportToken::forTask()`. The hash is in
  `tasks.taskUploadTokenHash`. The read token cannot carry it. The read token
  hash is empty for every capture. An older FOS must never receive a write
  token. `hostinfo.php` always sends `fogcontentupurl`, `fogcontentuppin` and
  `fogcontentuptoken`. They are empty unless FOS asked with `contentup=1`.
- **Eligibility.** The task is a unicast capture. The node is the task's own
  node. The node has "Accept captures over HTTPS" (`ngmAcceptUpload`) on, and
  "Serve images over HTTPS" (`ngmServeHttps`) on. The node has a valid pin.
  The node's FTP path and root path name the same folder. The endpoint writes
  under the root path. The main server prepares and moves under the FTP path.
  "Accept captures over HTTPS" is off by default, so a default install
  uploads over NFS.
- **The boot decides the hash.** The call that sends `contentup=1` either
  mints a token and stores its hash, or clears the hash. All tokens of a task
  end with the task. When the store fails, no token goes out.
- **A call that does not ask only sets a mark (#4130).** Two callers send no
  `contentup=1`. The first is a boot that captures over NFS (from USB, over
  `http://` or with no `fogpin=`). An earlier boot of the same task can have
  left a token. The second is a post-init script that calls `fetchHostInfo`
  while this boot captures over HTTPS. The server cannot tell them apart, and
  the second one needs its token. So the call ends no token. It writes the
  value `asked again` to `tasks.taskUploadIP`, over the address that got the
  token. Only that address can set the mark, because any client that knows the
  MAC can make the call. From another address the call writes a line in the
  fault log. A failed write also gives a line, and the answer stays the same.
- **A folder that NFS cannot write.** The files go to
  `<root>/dev-https/<host MAC>/`. The `dev/` export is read-write for every
  NFS client, so a client could swap `dev/<mac>` for a symlink between a check
  and a write. `dev-https/` sits under the read-only `/images` export. At mint
  time the main server creates both folders over the SFTP login that
  `TaskQueue::_moveUpload()` uses. The storage user owns them, so the move
  needs no permission change.
- **No committed file at mint.** The same SFTP step deletes every committed
  file in `dev-https/<host MAC>/`. A `.part` file stays for the `reset` of the
  node, which each client sends before its first `put` (#4172). The PHP worker
  of a cut-off client can still have that file open. Its disk space is free only
  after the file is emptied. The web user owns the file, so the storage user
  cannot empty it.
  The step treats a link or a directory inside the folder as a failure. A
  listing or a delete that fails is also a failure. When the SFTP step fails,
  no token is minted, a stored hash is cleared, and FOS uses NFS.
- **Three operations on `service/content.php`.** `reset` removes the regular
  files in the folder, and empties a `.part` file before it deletes it. An old
  worker then writes no more, and never deletes or renames the file that a newer
  boot made under the same name (#4172). `put` appends one piece of at most 32 MiB to
  `<name>.part`, only at the current size of that file. `commit` reads the
  file once, compares its size and SHA-256, and renames it to `<name>`. A
  mismatch deletes the `.part` file and answers 409. No operation creates the
  folder.
- **Access.** The token must match the hash of a live capture task whose node
  is this machine. The token alone names the task, as the read token does.
  FOS knows no task id, so the request carries none. The read operations never
  accept an upload token. The upload operations never accept a read,
  transfer, snapin or node credential. The folder name comes from the task's
  host on the server, never from the request.
- **No symlinks.** The endpoint runs `lstat` on `dev-https/`, the folder and
  the file before each operation. A symlink, or an entry of the wrong kind,
  answers 409. The `.part` file is created with `fopen($p, 'x')`. After each
  open, the endpoint checks that `/proc/self/fd/<n>` reads back under the
  folder. Files get mode 0664 from `umask(0002)`, never from `chmod`.
- **Two requests at once.** A `put` and a `commit` take `flock` on the
  `.part` file without waiting. A request that finds it taken answers 409 and
  writes nothing.
- **The move.** `TaskQueue::_moveUpload()` takes `dev/<mac>` when the task has
  no hash. When the task has a hash, it compares `dev-https/<mac>` with
  `dev/<mac>` on the node. The time of a folder is the newest time of the
  folder and its files.

  | `dev/<mac>` | Mark | The move takes |
  |---|---|---|
  | missing, or no files | any | `dev-https/<mac>` |
  | older | any | `dev-https/<mac>` |
  | newer | yes | `dev/<mac>`: a later boot captured over NFS |
  | newer | no | nothing, and the previous image stays |
  | the same time, or an unknown time | any | nothing, and the previous image stays |

  An HTTPS capture never mounts the share, so it leaves `dev/<mac>` as it was.
  A post-init script sets the mark, but `dev/<mac>` stays older.
- **Why the mark.** Each NFS client can write `dev/<mac>` and so make it newer.
  Without the mark, such a client could replace the image of an HTTPS
  capture. It can still make the checkout refuse the capture.
- **A retry of the move.** Before the move takes `dev/<mac>`, it clears the
  hash. A retry then never puts the partial HTTPS folder over the capture that
  landed.
- **No `dev-https/<mac>` on the node.** With a hash, the move then takes
  nothing. The capture landed already, or the last boot captured to another
  node. The message says to cancel the task and create a new one.
- **A node clock that is set back.** The partial HTTPS files can then look
  newer than the capture over NFS, and the move takes them. The mark does not
  help, because a post-init script sets it too.
- **A token that FOS did not use.** FOS can fail to use a minted token, for
  example when the reply is lost. Then `dev-https/<mac>` stays empty. So the
  move needs a committed file in it. Without one, the checkout fails, and the
  previous image stays. FOS also stops the task in that case.
- **After the move.** The move deletes nothing before the rename. The endpoint
  never creates the staging folder, so after the rename no `put` or `commit`
  can add to it. The move then deletes each `*.part` file in the image folder.
  A failed delete is a partial outcome and does not fail the move, because the
  capture landed. ImageVerify records the manifest as before.
- **Web server limits.** Each request carries at most 32 MiB with a known
  length. The installer caps the `content.php` location at 40 MiB: nginx
  `client_max_body_size 40m`, Apache `LimitRequestBody 41943040`. The rest of
  the vhost keeps its limit.

Paths around the property "only the holder of a live capture task's upload
token writes to that task's folder over HTTPS, and nothing follows a symlink":

- **NFS stays open (today's behavior).** The `dev/` export stays read-write
  while NFS is the fallback. Any client that reaches it can write any `dev/`
  folder. It cannot write the files of an HTTPS capture, because `dev-https/`
  and the image folder sit under the read-only export. When the task has the
  mark (#4130), a newer `dev/<mac>` lands instead of the HTTPS files. A
  post-init script that calls `fetchHostInfo` sets the mark, so such a capture
  has the trust of an NFS capture.
- **The host key (today's behavior).** With `FOG_HOSTKEY_ALLOWED_SOURCES`
  empty, any client that knows a host MAC can get that host's key and mint its
  upload token. That replaces the real token. Over NFS, that client can
  already write `dev/<mac>/`. A call without `contentup=1` gives that client
  nothing more: it ends no token, and only the address of the token can set
  the mark. Clients
  behind one NAT or proxy address count as one address here.
- **The reply channel.** The token is only as private as the `hostinfo.php`
  reply. FOS uses the upload values only from a reply fetched over TLS pinned
  with `fogpin=`.
- **Local users of the node.** A local user can still swap a path under
  `dev-https/`. They are outside this threat model.
- **A token after the move.** The move keeps the hash, so a checkout retry
  finds the same folder. The token still ends there: the endpoint serves only
  a live capture task, so a finished task answers 401.
- **Disk use (today's behavior).** A token holder can fill `/images`, as an
  NFS client can.

An older FOS never sends `contentup=1`, so it gets the three values empty and
keeps uploading over NFS.
