# Image files are served over HTTPS by the node that holds them

## Status

proposed

## Context

FOG moves image files four ways today, and each way has its own transport.

| Who reads the files | Transport today |
|---|---|
| FOS, on a deploy | An NFS mount of `storage=`, then `cat` of each file |
| A storage node, on replication | FTP. The master logs in to the node with the node's storage account and pushes with `lftp` |
| The agent, for a snapin | FTP from the web tier to the node, relayed through PHP |
| Another, independent FOG server | Nothing |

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
an `internal` location. No image byte passes through PHP. The installer adds
the location on every node. Apache is an open question below.

**The manifest is the index, and every consumer checks it.** A consumer
fetches the manifest first. It fetches only paths the manifest names. It
checks each file's size and SHA-256. A mismatch is fatal, as fos ADR-0003
requires. An image with no manifest for its current generation is not served
by this service. Its consumer falls back to its old transport. An admin's
Verify records the manifest, and the image then becomes eligible.

**Each kind of caller has its own credential, and each credential reads only
what it needs.**

| Caller | Credential | Reads |
|---|---|---|
| FOS, on a deploy | A per-task token. This extends ADR 0044's boot token from hostless tasks to every task that deploys an image. The server stores only its hash | The task's image, while the task is active |
| A node, on replication | The node's existing proof of identity, as in `service/nodecert.php` | The images of the node's storage groups |
| An independent FOG server | An API token (ADR 0027) with a new read permission for image transfer | The images that the token's grants name |

**The client checks the node's certificate with a pin.** `nodecert.php`
already issues each node a web certificate from the server's CA. FOS pins the
server's key with `fogpin=` (fos ADR-0020). That pin does not match a node. So
the server sends a pin for the chosen node next to its address, on the kernel
line. ADR-0020's reason applies: a pin comes from wherever the address comes
from.

**Consumers move one at a time. The old transports stay until each move is
proven.** A per-node setting picks the transport for that node's consumers.
Its default is the old transport. Removing NFS or FTP is a later decision, and
this ADR does not make it.

The order:

1. **FOS deploy (fos#126).** FOS fetches the manifest and stages the metadata
   files in `/tmp` (a real tmpfs since fos ADR-0021). It then streams each
   partition file into the same pipeline as today, and hashes it while it
   streams. Node choice is unchanged: #2407, the Location plugin, and load
   pick the node, and the server sends its URL in place of the NFS path.
2. **Replication.** A node fetches its groups' manifests, then fetches the
   files that are missing or that differ, and removes the files that are not
   in the manifest. The master no longer needs node passwords for this.
3. **A pull from an independent server (#2497).** This is replication pointed
   at a remote server, with an API token.
4. **Chunks (#2331).** The same service, addressed by chunk hash.

**Out of scope:** capture and any other write, multicast, and the agent's
snapin path. Capture still writes to `dev/` over NFS and moves the result with
SFTP. Multicast still reads the master's local disk. Each one needs its own
design.

## Consequences

- A deploy checks every byte against the manifest. NFS never did this.
- After step 2, the master no longer needs to hold node FTP passwords for
  replication. Replication traffic is encrypted.
- Both web server configurations change on every node, through the installer.
- TLS uses CPU on the node for each client. A modern core handles several
  deploy streams. A weak node with many clients may not. Measure this before
  the default changes. Integrity comes from the manifest, not from TLS, so a
  plain-HTTP setting per node stays possible.
- A per-task token is on the kernel line. Anyone who can read the PXE traffic
  can read it. The exposure is the same as ADR 0044's: one image, read-only,
  while one task is active.
- An image with no manifest keeps the old transport until someone verifies
  it. This is deliberate. A transport that checks nothing on some images is
  harder to trust than one that refuses them.

## Open questions

- **Apache.** nginx has `X-Accel-Redirect` built in. Apache needs
  `mod_xsendfile`, and no FOG install configures it today. Its packaging on
  each supported distribution needs checking. The fallback is PHP with every
  output buffer closed and `fpassthru()`, with its CPU cost measured. Choose
  before step 1.
- **Resume during a deploy.** `Range` makes a resume possible. FOS writes
  through a pipe into partclone, so a resume in the middle of a partition
  needs its own design. Step 1 does not resume: a dropped stream fails the
  task, as a failed NFS read does today.
- **Throughput against NFS and lftp.** Benchmark this on the same hardware
  before any default changes.
