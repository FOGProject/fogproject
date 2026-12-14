# An independent FOG server pulls images with a scoped token

## Status

proposed, 2026-12-14

This is step 3 of ADR 0046, for #2497.

## Context

ADR 0046 step 3 reads: "A pull from an independent server. This is
replication pointed at a remote server, with an API token." This ADR says how.

The use case comes from #2497. A school runs independent FOG servers. Each
one has its own database, storage and DHCP. One of them is a portable server
(a Mini PC). An admin connects it to one network, loads images from that
network's FOG server, and then takes it to a classroom with no uplink. Today
the admin loads it by hand: JSON export, JSON import, rsync of the image
folder, and then Verify.

What exists on `dev-branch`, and what this design reuses:

| Part | Where | What it does |
|---|---|---|
| The content service | `service/content.php`, `ContentEndpoint` | Serves `op=manifest`, `op=file` and `op=index` for one image from the node that holds it. A task token (step 1) or a signed node request (step 2) authorizes a read. |
| The node offer | `ContentToken::_offer()` | Picks the node, its URL and its pin. It needs `serveHttps = 1`, a pin, and a verified row for the image's current generation on that node. |
| The pull | `ImagePull`, `FOGSyncReplicator/imagepull.php` | Fetches the manifest, keeps the files that match, fetches the rest (from chunks when an index exists), checks each one, and removes the files the manifest does not name. A child process writes, as the storage account. A paused pull resumes in the next cycle. |
| Scoped tokens | ADR 0052, `APIToken`, `TokenScope` | A Bearer token carries a subset of its owner's permissions and an optional expiry. The site boundary of the owner applies. |
| A key outside the database | `SecretBox`, `PkiSecret` | Encrypts a secret that FOG must send, with a key file under the PKI root. A database dump holds no usable secret. |
| Export of one class | `GET /{class}/export` | A JSON document. References go by name. |

What does not exist:

- No credential lets a caller from outside the install read image content.
  The task token needs a task. The node request needs the shared storage
  password and a registered address.
- No route tells an outside caller which node holds an image, or which pin
  that node has.
- The puller has no record of a remote server, and no record of where a
  local image came from.

## Decision

### D1. Pull only

The server that wants an image pulls it. No server pushes to an independent
server. The source server does not know the puller, and it keeps no record of
it apart from the token that its admin issued.

So a server never forwards an image to a third server by itself. An image
reaches a server only when that server's admin asked for it, with a token
that the source's admin issued. This answers the "no unintended bridge"
requirement in #2497.

### D2. The credential is an ADR 0052 token with one new permission

- The source's admin creates an API-only user (`uAPIOnly = 1`) and a Bearer
  token for it. The token scope is `image.transfer`.
- `image.transfer` is a new action on the `image` node. It is added to the
  permission registry next to `view`, `create`, `edit`, `delete` and `task`.
  No role has it by default. A holder of `image.*` or `*` has it.
- The token reads the images that its owner's site scope allows (ADR 0052
  D7). An admin who wants to share some images and not others puts them in a
  site and gives the user that site.
- An expiry on the token is the source admin's choice. It is not required.
- ADR 0054 (client credentials) is accepted but not built. When it ships, a
  remote server record can hold a client id and a secret in place of a token.
  This design does not wait for it.

`image.view` is not enough, and it is not required. A read of an image's
bytes is a different power from a read of its row. A reporting token must not
be able to download every image.

### D3. Two new routes on the source

Both are on `/api/v1` only (ADR 0050). Both need `image.transfer`.

| Route | Answer |
|---|---|
| `GET /api/v1/image/transfer` | The images that the caller may pull: id, name, current generation, total size, and `transferable`. An image is transferable when a node holds a verified copy of its current generation and serves HTTPS. |
| `POST /api/v1/image/{id}/transfer` | A transfer grant for one image (D4). POST, because it writes a token row. |

The grant body:

| Field | Meaning |
|---|---|
| `image` | The image's definition, in the shape that `GET /image/export` emits for one row. References go by name. |
| `generation` | The generation that the grant reads. |
| `manifest` | The SHA-256 of the manifest body that the node serves for that generation. |
| `url`, `pin` | The node's content URL and its TLS pin, from `ContentToken::_offer()`. |
| `token` | The transfer token (D4). |
| `expires` | The token's expiry, ISO 8601. |

An image with no verified copy on a serving node answers 409 with a problem
document (ADR 0049) that says why. There is no fallback to another transport.

Both routes go into `OpenAPI::_classPaths()` in the same commit.

### D4. A transfer token reads one image generation from one node

- The grant mints a token of 64 hex characters from `random_bytes(32)`, as
  the task token is. The source stores only its SHA-256.
- A new table on the source, `contentTransfers`: `ctID`, `ctTokenHash`,
  `ctImageID`, `ctGeneration`, `ctNodeID`, `ctAPITokenID`, `ctExpires`,
  `ctCreated`.
- The token lives for one hour. A pull pass mints a new grant for each image
  it starts. A pull that runs past the hour asks for a new grant and goes on.
- `content.php` accepts the token on its Bearer path. When no live task holds
  the token, it looks the hash up in `contentTransfers`. The token then reads
  `op=manifest`, `op=file` and `op=index` for that image, at that generation,
  on that node only. `op=index` is allowed so that the chunk pull (#2331)
  works across servers.
- On each request, `content.php` also checks that the API token that minted
  the grant still resolves: enabled, not expired, owner present, owner still
  holds `image.transfer`. So a revoked API token stops every transfer it
  started, at the next request.
- A new generation on the source does not change a grant. The old grant reads
  the old generation until the node no longer has it, and then answers 404.
  The puller then asks for a new grant.
- FOGSyncReplicator removes expired rows at the start of each cycle.

The API token never reaches a node. The node sees only a short-lived token
that reads one image.

### D5. The puller trusts the source by a pin that its admin confirms

- A new table on the puller, `remoteServers`: `rsID`, `rsName`, `rsURL`,
  `rsPin`, `rsTokenCipher`, `rsStorageGroupID`, `rsEnabled`,
  `rsLastContact`, `rsLastError`.
- The admin enters the URL and the token. FOG connects, reads the source's
  certificate, and shows its SHA-256 SPKI pin. The admin compares it with the
  pin on the source's own FOG Configuration page and confirms. Only then does
  FOG store the record.
- The source's FOG Configuration page gets a read-only line that shows this
  server's pin. That pin is the one `MasterPin` already computes.
- Every request to the source pins `rsPin`, as step 2 pins the master. A
  public CA is not consulted. A source behind a Let's Encrypt certificate is
  pinned the same way.
- A changed pin stops every pull from that source. The record shows both pins
  and needs the admin to confirm again. A source that renews its certificate
  with a new key therefore needs that step on every puller.
- The token is stored encrypted with a new key file, `remote.key`, under the
  PKI root. The installer makes it once, as it makes `webhook.key`. It is not
  in the database or in `.fogsettings`.

### D6. The source names the hash; the node is not trusted for integrity

This is ADR 0046's rule, unchanged. The grant comes over the pinned channel
to the source's main server, and it names the manifest's SHA-256. The puller
fetches the manifest from the node and checks its hash against the grant.
Then it checks each file against the manifest, as step 2 does. A mismatch
fails the image.

The node pin comes from the same reply, so the node is as trusted as the
source's main server.

### D7. A pulled image is a local image with a link to its origin

- A new table on the puller, `remoteImages`: `riID`, `riRemoteServerID`,
  `riRemoteImageID`, `riRemoteName`, `riLocalImageID`, `riRemoteGeneration`,
  `riLocalGeneration`, `riAuto`, `riState`, `riMessage`, `riLastSuccess`.
- The admin opens a remote server, sees its transferable images, and picks
  one. FOG asks for a grant, and creates a local image row from the grant's
  `image` definition. The by-name references (OS, image type, partition type)
  resolve against the local tables. The local image belongs to
  `rsStorageGroupID`.
- `riAuto = 1` means the pull pass checks the source every cycle and pulls a
  new generation. `riAuto = 0` means a pull runs only on **Pull now**.
- The image edit page shows "Pulled from <server> (<remote name>)". It does
  not block an edit or a capture.

**The pull never overwrites local work.**

| Case | Result |
|---|---|
| A local image already has the same name, and no `remoteImages` row links it | Refused at pick time: Conflict. The admin renames one of the two. |
| A local image already uses the same path | Refused at pick time: Conflict. |
| A reference (an OS, an image type) does not exist locally | Refused at pick time: Conflict, with the missing name. |
| The linked local image has a new local generation since the last pull (a local capture, a local Verify of changed files) | The pull stops: Conflict. The admin either unlinks the image, which keeps it as a local image, or accepts the source's copy, which replaces it. |
| The source no longer offers the image (404, 403, or not transferable) | The local image stays as it is. State: Gone at source. Nothing is deleted. |
| An image with no `remoteImages` row | The pull never reads, writes or removes it. |

Step 2 removes files that the manifest does not name. That stays, and it
stays inside the linked image's own folder. Local-only images are outside its
reach.

### D8. The pull runs in FOGSyncReplicator, on the machine that holds the storage

- A new pass, after the step 2 node pass, in the same time budget
  (`ImagePull::PULL_PASS_SECONDS`).
- The target is the master of `rsStorageGroupID`. That node must be on the
  machine that runs the daemon, because the pull child writes to a local
  path. The remote server form refuses a group whose master is elsewhere.
- The pass reuses `ImagePull`: the child that runs as the storage account,
  the `.fog-pull/<id>` folder, the chunk pull, the pause and the resume. The
  difference is the source of the URL, the pin and the credential.
- After a pull, the local master holds a verified copy at the new local
  generation, with manifest rows from the source's manifest. Replication then
  carries it to the group's other nodes, by step 2 or by FTP.
- When `riAuto = 1` and the source's generation is the one already pulled,
  the pass reads the list route only. It mints no grant.

### D9. An unreachable source is an expected state

- A failure to connect (DNS, no route, connect timeout) sets
  `rsLastError` and keeps `rsLastContact`. It changes no image state and adds
  no failure count. The page says "Unreachable since <time>".
- A pin mismatch, a 401, or a 403 is a real failure. It shows on the server
  record and on each linked image.
- A pull cut off part way keeps its `.fog-pull/<id>` folder. The next pass
  that reaches the source resumes it: files already written and checked come
  back as `have`. A partial file is fetched again from its start. The chunk
  pull already limits that cost, so `Range` resume inside a file is not part
  of this design.

### D10. Groups and hosts are a second slice

Tom told the #2497 reporter that step 3 also carries hosts and groups. This
design does it with the export and import that exist, and no new sync engine:

- **Pull group** on a remote server fetches the source's group and its hosts
  through `GET /api/v1/group/export` and `GET /api/v1/host/export`, and runs
  the local class import. Names that exist are skipped, not overwritten, as
  the import does today.
- The token needs `group.view` and `host.view` in its scope as well.
- It is one-shot and manual. It has no subscription and no `riAuto`.
- `host/export` has no filter by group today. The slice adds one. Its brief
  settles the parameter.

This slice ships after D1 to D9.

### Out of scope

These requests from #2497 are not in this design. Tom declined them in his
reply of 2026-12-06:

- automatic network detection and selection of a source;
- per-interface traffic rules and interface isolation checks;
- policy matrices per image and per server (`riAuto` is the one switch);
- bidirectional sync, and push;
- the offline readiness check.

Also out of scope: snapins (ADR 0046 step 5), the post-init and post-download
scripts (ADR 0047), and a bandwidth limit. A bandwidth limit is one column
and one curl option. It is added when a tester reports the need.

## Preconditions

A default install does nothing new. Every item below must be set before a
pull works. Each one fails with a message, not silently, except where the
table says otherwise.

| Side | Precondition | Default | If it is missing |
|---|---|---|---|
| Source | `FOG_API_ENABLED` | on | The routes answer as for any API call with the API off. |
| Source | An API-only user with `image.transfer`, and a token scoped to it | none | The connect test answers 401 or 403. |
| Source | The image is verified at its current generation on a node | not verified | The list shows `transferable: false`; the grant answers 409. |
| Source | That node has **Serve images over HTTPS** (`serveHttps`) and a pin | off | Same as above. |
| Source | The puller can reach the node's registered address on port 443 | | The pull fails with curl's connect error. A node behind NAT, or on a private address that the puller cannot route to, cannot serve this pull. |
| Puller | `remote.key` exists | made by the installer that ships this | The remote server form refuses to store a token. |
| Puller | The master of the target group is on this machine | | The form refuses the group. |
| Puller | The pull helper (step 2) is installed | installed | The image fails with the step 2 message. |

**The handshake, and its silent failure.** The source sends `manifest` in
the grant, and the puller must check it. If the puller skips the check, the
node is trusted for integrity and no error shows. The build's test serves a
manifest whose hash differs from the grant and expects the image to fail.

## Trust-check hunks this design adds

| Function | What now passes that did not before |
|---|---|
| `ContentEndpoint::handle()`, Bearer path | A transfer token from `contentTransfers`, for its one image, generation and node. Before, only a live task's token. |
| `Authorization` registry and `resolveApiPermission()` | `image.transfer`, a new action, required by the two new routes. |
| The puller's request code | A source's certificate, when it matches the pin the admin confirmed. |

## Paths around the checks

The design claims two properties: the serving node is not trusted for
integrity, and a token reads only the images its owner may pull. Each path
below goes around one of them.

| Path | Gap | Decision for Tom |
|---|---|---|
| The first connect | The pin is trusted on first use. An admin who does not compare it with the source's page can confirm an attacker's pin. | Show both pins side by side and require the confirm. No stronger check without a shared CA. |
| A stolen portable server | Root on the puller has both the database and `remote.key`, so it has the token. | The source revokes the token. The docs say so. Expiry on the token limits the window. |
| A leaked transfer token | It reads one generation of one image, from one node, for up to an hour. | Accept. Same shape as the task token. |
| The legacy credentials | The `fog-api-token` pair and basic auth carry the owner's full permissions (ADR 0052 D9). A caller with them and `image.transfer` can mint grants. | Accept, as ADR 0052 D9 does. They need the same permission. |
| A source admin | The source's admin controls what the grant names. A hostile source can serve a bad image with a matching manifest. | Accept. The puller's admin chose to trust that source. The image row shows where it came from. |

## Consequences

- The portable server in #2497 loads images with one click per image, and
  keeps them current with `riAuto` while it is connected.
- A local image is never changed by a pull unless the admin linked it.
- Two new tables on each side, one new permission, two routes, one key file.
- The source's content service now serves callers from outside the install.
  The node offer and the token checks are the same code as step 1, so the
  attack surface is one more token type, not a new endpoint.
- Every request costs one more lookup on `content.php` when the task lookup
  misses: the `contentTransfers` row and the minting API token.

## Slices

| Slice | Contents |
|---|---|
| 3a, source | `image.transfer`, the two routes, `contentTransfers`, the `content.php` Bearer change, the pin line on FOG Configuration, OpenAPI. |
| 3b, puller | `remote.key` in the installer, `remoteServers`, `remoteImages`, the pages, the pull pass. |
| 3c | D10, groups and hosts. |

3a and 3b ship as one release, because neither does anything alone. Each
slice ships with its docs (fog-docs `management/web/` and a `kb/reference/`
page).

## Alternatives considered

| Alternative | Why not |
|---|---|
| The node accepts the API token directly. | The long-lived token then reaches every serving node and its logs. The grant keeps it on the main server. |
| `image.view` authorizes the transfer. | A read-only reporting token could download every image. |
| A new sync engine for independent servers. | ADR 0046 says step 3 is replication pointed at a remote server. `ImagePull` already does the hard parts: the child, the chunks, the resume. |
| Push from the source. | It needs the source to hold the puller's credential, and it can forward an image the puller's admin did not ask for. |
| Trust a public CA instead of a pin. | Most FOG servers use the installer's own CA. One rule for both cases is simpler, and a pin also stops a mis-issued public certificate. |
| Wait for ADR 0054 client credentials. | Not built. A scoped token works now, and a record can move to a client later. |
| Block capture on a linked image. | A new gate on capture. The generation check in D7 already stops the pull from overwriting local work. |
