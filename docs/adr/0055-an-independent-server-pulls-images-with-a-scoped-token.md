# An independent FOG server pulls images with a scoped token

## Status

accepted, 2026-12-14, on the maintainer's approval of 2026-12-14 of the
trust changes below: the `imagetransfer.pull` node, the Bearer-only grant
route, the transfer token on the `content.php` Bearer path, and the pin that
the puller's admin confirms.

This is step 3 of ADR 0046, for #2497.

## Amended 2026-12-14

This replaces the rule "disable the image for the whole download" in D8 and
D9 with a staged swap. The maintainer approved it on 2026-12-14 ("yes, do the
staged swap in 3b"). It applies to the step 2 node pull as well, because both
pulls share the child process (#2810). A node pull is a behavior change: a
node now needs free space for the changed files of a generation, plus 256 MiB.
A pull that stops before the move leaves the old generation whole.

The maintainer also approved, on 2026-12-14 ("yes, add the remoteserver
permission"), the `remoteserver` permission node. No role holds it after an
upgrade. The Pick action also needs `image.create`.

Build changes against the text below:

- `remoteImages` also holds `riPullGeneration`, `riPullRequested`,
  `riLastAttempt` and `riCreated`. `remoteServers` holds `rsPin`,
  `rsPendingPin`, `rsTokenCipher`, `rsStorageGroupID`, `rsEnabled`,
  `rsLastContact`, `rsUnreachableSince`, `rsLastError` and `rsCreated`.
- The schema step is 563. The foreign keys are in group 20.
- The verification state `pulling` is shown in the UI. The API reports it as
  `notverified` (D8).
- A picked image starts with `isEnabled = 0` and `allowRemotePull = 0`. The
  first successful pull restores `isEnabled` from `riWasEnabled`, which holds
  the source's value.
- `Image::save()` refuses `isEnabled = 1` on a linked image while `riState` is
  `moving` or the image was never pulled (`riLastSuccess` is NULL).
- The puller has no REST route. `RemoteServer` and `RemoteImage` are not in
  `Route::$validClasses`. `rsTokenCipher` is in the sensitive-field map.

Amended 2026-12-23 (#3089): D10 has the export that a later sync of hosts and
groups reads.

Amended 2026-12-24 (#3577): a WIM image can be offered for remote pull. A
transfer token reaches the same images as before, plus the WIM images that have
the **Allow remote pull** box ticked. Nothing else widens. The permission
(`imagetransfer.pull`), the object scope, the box, the token lifetime and the
checks of `service/content.php` do not change. One check is added, and it only
narrows. A caller that does not name the engine `wim` gets no WIM image (D3).
The box belongs to the image row, and the files belong to the folder. A pull of
a ticked image gives the whole `image.wim`, with every index in it. That is
also true when an unticked image uses the same folder. A ticked Partclone image
on that folder needs no `engines` value. This is how shared folders work today.

Amended 2026-12-25 (#3089): the source side of a snapin pull. It is built
beside the image pull and shares none of its credentials.

- **Permission.** `snapintransfer.pull`, on its own node. No role holds it after
  an upgrade. It is enough alone, and it gives no other access to snapins.
- **`*` does not include it.** The scope of the API token must hold
  `snapintransfer.pull` by name. A token scoped `*`, and an old token with no
  scope, are refused with 403. The owner must hold the permission too, and
  there a `*` role counts, as for any permission.
- **Box.** `snapins.sAllowRemotePull`, off by default. Only `snapin.edit`
  changes it. A create, an import and a restore leave it off.
- **Routes.** `GET /api/v1/snapintransfer` lists the shared snapins, and
  `POST /api/v1/snapintransfer/{id}` mints a grant. Both take a Bearer token
  over HTTPS only. Snapin arguments are never sent, only whether there are any.
- **Token kind.** `fogsnapin_` and 64 hexadecimal digits, in `snapinTransfers`,
  as a SHA-256. It lives for 300 seconds. It is bound to one snapin, one node,
  one API token, and the SHA-512 and size of the file. `service/content.php`
  takes it only with `kind=peer-snapin`, and it opens no other path there.
- **Node operation.** `snapinTransferCheck`. A storage node sends the token on
  the signed node channel, and the main server answers with the file, its hash
  and its size only when the grant names that node.
- **Check on every download.** The main server reads the API token, its owner,
  the scope, both objects, the box, the recorded hash and the node again.

`docs/development/remote-fog-snapin-transfer.md` has the requests, the limits
and the retry.

## Amended 2026-12-29

**A source lists its printers, and a receiver links each one to a local printer
by hand (#3089).**

- **Permission.** `printercatalog.export`, a new node. No role holds it after an
  upgrade, and the replication token card does not add it. The scope of the API
  token must hold it by name: `*`, and an old token with no scope, are refused
  with 403. The owner must hold it and `printer.view`.
- **Route.** `GET /api/v1/printercatalog`, with a Bearer token over HTTPS only.
  It lists only the printers that the owner may see.
- **What is sent.** The ID, the name, the type, and whether a driver file and a
  settings file are set. The address, the port, the URI, the model, the
  description and both paths are never sent. The receiver enters its own values.
- **Link key.** `remotePrinters` holds the pairing, the server ID of the source
  and the source printer ID. A link is never made by name. Two source printers
  can link to one local printer.
- **What the administrator saw.** A map and an unlink post the link of the list,
  and a map also posts the name and the type. A difference is refused with 409.
- **New address.** It deletes the links of the pairing in the same transaction,
  because an ID of the old source means nothing on another one.
- **Unknown type.** The source leaves out a printer of a type that it does not
  know. The receiver lists one that only the source knows, and refuses to map it.
- **Deleted source printer.** Its link stays, and the list shows it as "No longer
  on the source server". It can only be unlinked.
- **Audit.** The link rows hold no path. A printer that is created here has its
  own row, with its paths, as on the printer page.

`docs/development/remote-fog-printer-catalog.md` has the request, the link and
the audit.

## Context

ADR 0046 step 3 reads: "A pull from an independent server. This is
replication pointed at a remote server, with an API token." This ADR says how.

The use case comes from #2497. A school runs independent FOG servers. Each
one has its own database, storage and DHCP. One of them is a portable server
(a Mini PC). An admin connects it to one network, loads images from that
network's FOG server, and then takes it to a classroom with no uplink. Today
the admin loads it by hand: JSON export, JSON import, rsync of the image
folder, and then Verify.

What exists on `dev-branch`:

| Part | Where | What it does |
|---|---|---|
| The content service | `service/content.php`, `ContentEndpoint` | Serves `op=manifest`, `op=file` and `op=index` for one image from the node that holds it. A task token (step 1) or a signed node request (step 2) authorizes a read. |
| The node offer | `ContentToken::_offer()` (private) | Gives a node's URL and pin for a deploy task. It needs a deploy task on that node, `serveHttps = 1`, a pin, and a verified row for the image's current generation. |
| The pull | `ImagePull`, `FOGSyncReplicator/imagepull.php` | Fetches the manifest, keeps the files that match, fetches the rest (from chunks when an index exists), checks each one, and removes the files the manifest does not name. A child process writes, as the storage account. A paused pull resumes in the next cycle. |
| Scoped tokens | ADR 0052, `APIToken`, `TokenScope` | A Bearer token carries a subset of its owner's permissions and an optional expiry. The owner's site boundary applies. |
| A key outside the database | `SecretBox`, `PkiSecret` | Encrypts a secret that FOG must send, with a key file under the PKI root. A database dump holds no usable secret. |
| Export of one class | `GET /{class}/export` | A JSON document. References go by name. |

What step 2 assumes, and step 3 cannot:

- **One database.** `ImagePull::eligible()` calls `StorageNode::pullEligible()`,
  which refuses a master and needs the master's verified row. The image id is
  the same on both ends. The result row is the source's generation.
- **A shared secret.** `_request()` signs with `FOG_STORAGENODE_MYSQLPASS` and
  sends `X-FOG-Node-*` headers from the node's registered address. A foreign
  server must never see that MAC: it could guess the storage password
  offline.
- **A path from the same install.** `_deleteExtra` removes, recursively, every
  file under the image folder that the manifest does not name. With one
  database, the folder is one an admin of this install chose.
- **No manifest on the puller.** Step 2 writes no `imageManifestFiles` rows.
  Only `ImageVerify` does.
- **A file goes live as soon as it is checked.** `_place()` renames each file
  into the image folder. A cut pull leaves a folder with files of two
  generations.

So step 3 reuses the child, the chunk pull and the checks. It replaces the
eligibility, the request, the id mapping, the path choice and the result
record. D8 names each seam.

## Decision

### D1. Pull only

The server that wants an image pulls it. No server pushes to an independent
server. The source does not know the puller. It keeps no record of it apart
from the token its admin issued and the grants that token minted.

So a server never forwards an image to a third server by itself. An image
reaches a server only when that server's admin asked for it, with a token
that the source's admin issued. This answers the "no unintended bridge"
requirement in #2497.

### D2. The credential is an ADR 0052 token with one new permission node

- The source's admin creates an API-only user (`uAPIOnly = 1`) and a Bearer
  token for it, scoped to `imagetransfer.pull`.
- `imagetransfer` is a new node in the permission registry, with one action,
  `pull`. This follows `bootpin.reveal` and `firmware.approve`: a separate
  power gets its own node. No schema step seeds it. Only a holder of `*` has
  it until an admin grants it to a role.
- It is a new node, not `image.transfer`. A role or a token that holds
  `image.*` today must not gain the bytes of every image on upgrade.
- Sites do not limit which images a token reads. Core does not scope images
  by site: `SiteScope` scopes hosts, users, groups and user groups, and leaves
  images unscoped on purpose (its class docblock). The routes and
  `content.php` still call `Authorization::objectInScope('image', ...)`, so a
  plugin that scopes images through `OBJECT_SCOPE_CHECK`, `API_SCOPE_WHERE`
  or `API_SCOPE_IDS` narrows the list, the grant and every content request.
  (Corrected 2026-12-14 in the slice 3a PR. The first text said the owner's
  site limits the images. That was wrong.)
- Each image has an **Allow remote pull** box, off by default
  (`imageAllowRemotePull`). The list, the grant and every content request need
  it. So a token reads only the images that the source's admin ticked.
  Approved by the maintainer on 2026-12-14.
- An expiry on the token is the source admin's choice. It is not required.
- ADR 0054 (client credentials) is accepted but not built. When it ships, a
  remote server record can hold a client id and a secret in place of a token.
  This design does not wait for it.

### D3. Two new routes on the source, on `/api/v1` only

Both need `imagetransfer.pull`.

| Route | Query | Answer |
|---|---|---|
| `GET /api/v1/imagetransfer` | `engines`, optional | The images that the caller may pull: id, name, current generation, total size, and `transferable`. An image is transferable when at least one node holds a verified copy of its current generation and can serve it (D3a). A transferable image can also include `createdTime`, its recorded UTC capture time in `YYYY-MM-DD HH:MM:SS`. |
| `POST /api/v1/imagetransfer/{id}` | `engines`, optional | A transfer grant for one image (D4). `201 Created`, because it writes a token row. |

`engines` names the imaging engines that the caller can pull, joined with
commas: `engines=partclone,wim` (#3577). Only the exact name `wim` has an
effect. Without it, the list leaves out every WIM image, and the grant of one
answers 409. So a puller from before #3577 cannot store a WIM image as a
Partclone image. A Partclone image never needs the parameter.

**The grant route takes a Bearer API token only.** A session, basic auth or
the legacy token pair answers 401 with `auth.bearer_required` and
`WWW-Authenticate: Bearer` (RFC 6750 §3). A grant must
name the API token that minted it, so that `content.php` can check that
token on every request (D4).

**The grant body:**

| Field | Meaning |
|---|---|
| `image` | The image's definition, in the shape that `GET /image/export` emits for one row. References go by name. The puller ignores its `path` (D7). It also has `wimIndex` and `wimAppliedBytes`, which the export leaves out (#3577). The pick copies `wimFastStartupOff` (#3790) of an image of either engine (#4014), `wimRecovery` (#3578) of a WIM image only, and `cleanBootEntries` (#3989) of a Partclone image only. A later pull does not change them, because what a deploy does is a choice of the server that deploys. |
| `generation` | The generation that the grant reads. |
| `manifest` | The SHA-256 of the manifest body that the node serves for that generation. |
| `url`, `pin` | The chosen node's content URL and TLS pin. |
| `token` | The transfer token (D4). |
| `expires` | The token's expiry, RFC 3339 with a zone (ADR 0050 §9). |

The response carries `Cache-Control: no-store`.

**Errors** are ADR 0049 problem documents:

| Status | Code | When |
|---|---|---|
| 404 | the standard not-found code | No such image, an image without the **Allow remote pull** box, or an image outside the caller's object scope (only a plugin scopes images; see D2). The three are not told apart. |
| 409 | `imagetransfer.not_verified` | No node holds a verified copy of the current generation. |
| 409 | `imagetransfer.no_serving_node` | A verified copy exists, but no node that holds it has `serveHttps` and a pin. |
| 409 | `imagetransfer.engine_unsupported` | The image is a WIM image, and `engines` does not name `wim`. No token row is written. |

There is no fallback to another transport.

**Routing.** ADR 0050 §1 sends both prefixes through one route table. A new
path under `/image/...` would change a frozen unversioned answer, because
`GET /image/transfer` matches the list route today. So the class is a new
name, `imagetransfer`, that no unversioned route owns. Its routes are
dispatched only when the request version is 1. An unversioned request to
`/imagetransfer` answers 404, and a test pins that. Both routes are listed
only in the v1 document (`OpenAPI::_imageTransferPaths()`, emitted when the
document is v1). The unversioned document omits them.

### D3a. The grant names one node, chosen by a rule with no task

- A new public `ContentToken::nodeOffer(Image, StorageNode)` holds the
  checks of `_offer()` that do not need a task: `serveHttps`, an address, a
  pin, a verified row for the current generation. `_offer()` calls it after
  its task checks, so the deploy path is unchanged.
- The node is the master of the image's primary storage group, when it
  passes `nodeOffer()`. Otherwise it is the lowest node id that passes. The
  source chooses; the puller does not.
- The puller must reach that node's registered address on port 443. A source
  admin whose nodes sit behind NAT sets the master as the serving node.

### D4. A transfer token reads one image generation from one node

- The grant mints a token of 64 hex characters from `random_bytes(32)`, as
  the task token is. The source stores only its SHA-256.
- A new table on the source, `contentTransfers`: `ctID`, `ctTokenHash`
  (UNIQUE), `ctImageID`, `ctGeneration`, `ctNodeID`, `ctAPITokenID`
  (NOT NULL), `ctExpires`, `ctCreated`.
- The token lives for one hour. A pull that runs past the hour asks for a new
  grant and goes on.
- `content.php` accepts the token on its Bearer path. When no live task holds
  the token, it looks the hash up in `contentTransfers`. The token then reads
  `op=manifest`, `op=file` and `op=index` for that image, at `ctGeneration`,
  on that node only. It reads `ctGeneration`, not the image's current
  generation. `op=index` lets the chunk pull (#2331) work across servers.
- **On every request, `content.php` checks the minting API token again,** in
  the same way a request with that token is checked:
  - the token resolves (`APIToken::lookup()`: enabled, not expired, owner
    present);
  - the owner's permissions intersected with `atScopes` still cover
    `imagetransfer.pull`;
  - the image is still inside the owner's object scope (a plugin's; core
    does not scope images, see D2).
  Any failed lookup or error answers 401. It fails closed.
- So a revoked API token, a narrowed scope or a plugin scope change stops every
  transfer that the token started, at the next request.
- A capture on the source purges the older manifest rows
  (`ImageManifestFileManager::purgeOlder()`). A grant for the old generation
  then answers 404, and the puller asks for a new grant.
- FOGSyncReplicator on the source removes expired rows at the start of each
  cycle.

The API token never reaches a node. A node sees only a short-lived token that
reads one image generation.

### D5. The puller trusts the source by a pin that its admin confirms

- A new table on the puller, `remoteServers`: `rsID`, `rsName`, `rsURL`,
  `rsPin`, `rsTokenCipher`, `rsStorageGroupID`, `rsEnabled`,
  `rsLastContact`, `rsLastError`.
- The admin enters the URL. FOG connects **with no `Authorization` header**,
  reads the certificate, and shows its SHA-256 SPKI pin. The admin compares
  it with the pin on the source's own FOG Configuration page and confirms.
  Only then does FOG ask for the token, and only then does it send the token,
  pinned, for the connect test.
- The source's FOG Configuration page gets a read-only line that shows the
  pin of its configured web URL (`FosTlsPin::localPin()`). That is the
  certificate the puller meets. `MasterPin` is not used: it pins the master
  record's address, which can differ behind a proxy or a name-based vhost.
- Every request to the source pins `rsPin`. A public CA is not consulted. A
  source behind a Let's Encrypt certificate is pinned the same way.
- A changed pin stops every pull from that source. The record shows both pins
  and needs the admin to confirm again. A source that renews its certificate
  with a new key therefore needs that step on every puller.
- The token is stored encrypted with a new key file, `remote.key`, under the
  PKI root. The installer makes it once, as it makes `webhook.key`. It is not
  in the database or in `.fogsettings`.
- `rsLastError` stores curl's error or the problem code. It never stores a
  response body.

### D6. The source names the hash; the node is not trusted for integrity

This is ADR 0046's rule, unchanged. The grant comes over the pinned channel
to the source's main server, and it names the manifest's SHA-256. The puller
fetches the manifest from the node and checks its hash against the grant.
Then it checks each file against the manifest, as step 2 does. A mismatch
fails the image.

The node pin comes from the same reply, so the node is as trusted as the
source's main server.

The puller checks the grant's `url` before it uses it:

- the scheme is `https`, with no user information;
- the path ends in `service/content.php`;
- the host is not a loopback, link-local or unspecified address, in any
  form, IPv4-mapped included.

### D7. A pulled image is a local image with a link to its origin

**A new table on the puller, `remoteImages`:** `riID`, `riRemoteServerID`,
`riRemoteImageID`, `riRemoteName`, `riLocalImageID` (UNIQUE),
`riRemoteGeneration`, `riLocalGeneration`, `riManifestSha256`, `riAuto`,
`riWasEnabled`, `riState`, `riMessage`, `riLastSuccess`. (`riRemoteServerID`,
`riRemoteImageID`) is UNIQUE.

**Pick.** The admin opens a remote server, sees its transferable images, and
picks one. FOG asks for a grant. In one transaction, it creates a local image
row from the grant's `image` definition, its `imageGroupAssoc` row to
`rsStorageGroupID`, and its `remoteImages` row. The by-name references (OS,
image type, partition type) resolve against the local tables.

**The puller chooses the local path.** The source's `path` is a suggestion
only. The local path:

- is one folder name, with no `/`;
- is not a reserved name under the storage root (`dev`,
  `postdownloadscripts`, `postinitscripts`, `.fog-pull`, and any other name
  that `Image::save()` refuses);
- is not a folder that exists already;
- is not the path of another image.

The default is the source's name, made safe. A clash adds a suffix, and the
admin sees the result before the pick runs.

**Pull all images (amended 2026-12-29, #3089).** The option "Pull all images
that this server offers" (`rsPullAll`) is off by default. While it is on, the
pull pass picks each transferable image that has no link, with `riAuto = 1`. It
uses the name on the source and never adds a number to it. It makes the same
checks as a pick.

- **The user.** `rsPullAllUser` is the user who turned the option on. The pass
  acts as that user, with the permissions and sites that the user has now. It
  needs `remoteserver.edit`, `image.create`, and a storage group that the user
  can see. It checks this again in the transaction of each image, after it
  locks the server row. A user who is gone, disabled or no longer allowed adds
  no image, and the server card says why. The linked images still update. The
  reason is in `rsPullAllError`, apart from `rsLastError`, which each contact
  that works clears. It goes when a pass finds that the user may add images
  again, and when the option is turned off or taken over.
- **A new token, pin or storage group** gives the option to the user who saves
  it, when that user may turn it on. Otherwise the option goes off.
- **A new address** turns the option off.
- **`remoteImageOffers`** (`rioRemoteServerID`, `rioRemoteImageID`,
  `rioReason`) holds each source image that was handled. An empty reason means
  that the image was linked once. When its link is gone, somebody here unlinked
  or deleted it, and the pass does not add it again. A pick still works.
  Another reason says why the image was not added. The pass tries that image
  again each time.
- **Who reads a reason:** an unrestricted user, and the user of the option while
  that user can see the storage group. A reason can name an object that other
  users cannot see.

**`riAuto`.** `1` means the pull pass checks the source every cycle and pulls
a new generation. `0` means a pull runs only on **Pull now**.

**The image edit page** shows "Pulled from <server> (<remote name>)". It does
not block an edit or a capture.

**The pull never overwrites local work.** Before a pull of a new source
generation, FOG compares the local image with what it last pulled: the local
generation against `riLocalGeneration`, and the local manifest's SHA-256
against `riManifestSha256`. Verify does not change the generation, so the
manifest comparison is what catches a changed file.

| Case | Result |
|---|---|
| A local image already has the same name, and no `remoteImages` row links it | Refused at pick time: Conflict. The admin renames one of the two. "Pull all images" leaves the image out and shows the reason. |
| The address, pin, token or storage group of the server changed while the source answered a pick | Refused: Conflict. Nothing is created. The admin loads the list again. |
| The source lists an ID outside 1 to 2147483647 | The image is not shown and not picked. |
| A reference (an OS, an image type) does not exist locally | Refused at pick time: Conflict, with the missing name. |
| The source sent an unknown imaging engine, or WIM values that this server cannot use (#3577) | Refused at pick time: nothing is created. On a later pull, no file moves and the state is `failed`. A half-moved image stays `moving`. |
| The source image has another imaging engine than the local image (#3577) | No file moves and the state is `failed`. A half-moved image stays `moving`. The admin picks the image again. |
| The pulled `image.wim` of a WIM image cannot be read, or does not hold the index that the source named. For an imported file, also: FOG cannot deploy that edition, or its applied size is not the one the source named (#3577) | No file moves and the state is `failed`. A half-moved image stays `moving`. |
| A pulled WIM file was neither captured nor imported (#3577) | The pull ends, and the local copy is Not verified. |
| The linked image has a new local generation, or a manifest that differs from the one pulled | The pull stops: Conflict. The admin either unlinks the image, which keeps it as a local image, or accepts the source's copy, which replaces it. FOG checks this until the first file moves, also when a pull resumes. A picked image that was captured or imported before its first pull is a Conflict too (#3635). So is a first pull into a folder that holds files that no pull put there; an empty folder is not (#3647). |
| The source no longer offers the image (404, 403, or 409) | The local image stays as it is. State: Gone at source. Nothing is deleted. If this happens during a pull, the image stays disabled (D9). |
| An image with no `remoteImages` row | The pull never reads, writes or removes it. |

The removal of files that the manifest does not name stays. It runs only
inside a linked image's own folder, which the puller chose.

### D8. The pull runs in FOGSyncReplicator, through named seams of ImagePull

- A new pass, after the step 2 node pass, in the same time budget
  (`ImagePull::PULL_PASS_SECONDS`).
- The target is the master of `rsStorageGroupID`. It must be on the machine
  that runs the daemon, because the pull child writes to a local path. The
  remote server form refuses a group whose master is elsewhere.

**The seams.** A remote pull reuses the child, the `.fog-pull/<id>` folder,
the chunk pull and the file checks. These parts are replaced, through a
source object that `ImagePull` takes in place of the master row:

| Seam | Step 2 | Step 3 |
|---|---|---|
| Eligibility | `StorageNode::pullEligible()` | `riAuto` or **Pull now**, the target is local, no Conflict, and the server is enabled |
| Request | HMAC headers, `CURLOPT_INTERFACE`, the master's pin | `Authorization: Bearer <transfer token>`, the grant's pin, no interface binding. **No `X-FOG-Node-*` header and no MAC.** A test asserts this. |
| Image ids | One id on both ends | The local id for the folder and the record, the remote id for the grant |
| Result record | The source's generation into `imageVerifications` | See below |

**A pull stages its files and swaps them in last (amended 2026-12-14).** The
pull no longer writes into the live image folder while it downloads. It
works in three phases, in the shared child (`FOGSyncReplicator/imagepull.php`):

- **Stage.** The child lists each manifest file as `have` (live and right),
  `staged` (kept from an earlier pass) or `need`. It fetches each `need` file
  into `<root>/.fog-pull/<localImageId>/` and checks it there. A staged file
  stays only if its sidecar path and size match the manifest and its SHA-256
  matches again at the next listing. The child does not trust a stat compare.
  Chunk reuse still reads the old live files, which stay in place until the
  move.
- **Gate.** Before the first fetch, the child compares the free space under
  the storage root with the size of the `need` files plus 256 MiB
  (`FREE_RESERVE`). With too little space, the image fails with a message that
  names the space needed and the space free. There is no fallback to an
  in-place pull. When every file is staged and checked, the child reports
  `ready` and waits for the parent to answer `move`.
- **Files before the first pull.** Nothing is on record to compare with, so the
  child looks in the image folder itself: before the listing, and again before
  `ready`. If the folder holds a file, the child reports `occupied`, changes
  nothing there, and the link is a Conflict (#3647). The check does not run after
  **Accept source copy**, and not for a link that is `moving`.
- **Move.** The child renames each staged file into place, then removes the
  files that the manifest does not name, then removes its staging folder. A
  move is idempotent: a file already moved is `have` on a re-run.

For the remote pull, the parent answers `move` through `beforeMove()`:

- FOG takes the lock of the image and the lock of its folder, and holds both
  until the pull ends. A capture holds them while its files land. If one is
  busy, the pull waits for the next pass (#3635).
- FOG sets `isEnabled = 0`. `Host::createImagePackage()` then refuses a deploy
  with "Image is not enabled". The disable comes before the checks, so no task
  can be created between a check and the disable.
- FOG checks for an active task on the image (a task or a multicast session).
  If one exists, the pull waits with the message "Waiting: a task uses this
  image".
- FOG compares the local copy with the last pull again (D7), because a capture
  can end during the download. A difference is a Conflict. A pull that is
  already `moving` skips this check: its folder holds files of two generations,
  and only the pull can repair it.
- After a wait or a Conflict, `isEnabled` goes back to the value that FOG read.
  A first pull reads `0`, so the empty image stays disabled.
  A pull that is already `moving` stays disabled.
- Only after every check does FOG set `riState = moving` and record the value
  in `riWasEnabled`. A resume never overwrites `riWasEnabled`.
- It sets the local master's verification row to `pulling`, so the Integrity
  tab says why.
- While `riState` is `moving`, or the image was never pulled, the image edit
  page and the API refuse to set `isEnabled = 1` on the image.
- The result transaction (below) puts `isEnabled` back to `riWasEnabled`.

The step 2 node pull stages the same way (#2810). Its gate has no disable and
no task check. When the move changes a file, the parent asks once more whether
an image in Recently Deleted needs the files in that folder (#3834). It asks
once more whether the image is eligible (#3806), and then sets the node's
verification row to `pulling`. Then it answers `move`. An image that
is not eligible any more waits for the next pass. So does one whose folder is
needed: the row says why, and the staged files stay until the pull may go on.

**Tests.** The cut-pull test (`tests/remote-pull-cut-db.test.php`) stages one
changed file, then cuts the pull. The live folder still holds the old
generation, the image is enabled, and `Host::createImagePackage()` accepts a
deploy for it. A resume then fetches the rest, moves the files, bumps the
generation and restores `isEnabled`. A second case kills the pull after the
first move: the image stays disabled and `moving`, and the next pass finishes.
Run against the child from before the amendment, the "live file is the old
generation" check fails.

**The result.** When every file is checked, one transaction:

- increases the local image's generation by one;
- writes the source's manifest rows under the new local generation;
- calls `purgeOlder()` for the image;
- writes the local master's verification row as `verified` at the new
  generation;
- puts the image's `isEnabled` back to `riWasEnabled`;
- sets `riLocalGeneration`, `riRemoteGeneration`, `riManifestSha256` and
  `riLastSuccess`.

Replication then carries the image to the group's other nodes, by step 2 or
by FTP.

**One sweep per storage root.** The step 2 pass and the step 3 pass can use
the same storage root. Each sweep would remove the other's paused folder. So
the daemon runs one sweep per root, after both passes, with the union of
both keep lists. An image whose storage pool cannot be resolved is kept on
every root, and a pass that ends by an exception runs no sweep (amended
2026-12-25).

When `riAuto = 1` and the source's generation is the one already pulled, the
pass reads the list route only. An idle link can use `createdTime` from that
list to fill a missing local capture time if the local generation and manifest
still match the last successful pull. An older source can omit the field.
This pass mints no grant and changes neither the image files nor the generation.
**Pull now** still checks the remote manifest and can use the capture time in
its grant. A new source generation continues to refresh the capture metadata.

### D9. An unreachable source is an expected state

- A failure to connect (DNS, no route, connect timeout) sets `rsLastError`
  and keeps `rsLastContact`. It changes no image state and adds no failure
  count. The page says "Unreachable since <time>".
- A pin mismatch, a 401 or a 403 is a real failure. It shows on the server
  record and on each linked image.
- A cut pull (amended 2026-12-14) keeps the old copy whole, enabled and
  deployable. It keeps its `.fog-pull/<id>` folder and its `pulling` row,
  with the message "Paused: ...". A cut is a curl error, status 0, a 5xx
  during a fetch, or a network error on the manifest request. The next pass
  that reaches the source resumes it. A staged file comes back as `staged`
  and is checked again. A partial `.part` file is deleted and fetched again
  from its start. The chunk pull already limits that cost, so `Range` resume
  inside a file is not part of this design.
- A storage pool that is not available, or an image whose engine is being
  changed, is a wait and not a failure (amended 2026-12-25). The link stays
  `pulling` or `moving` with the message "Waiting: ...", and every pass tries
  again.
- A cut during the move phase leaves the image disabled, `riState = moving`
  and `riWasEnabled` kept. The image cannot be deployed until a pass finishes
  the moves. An unlink in this state keeps the image disabled, and the page
  says that its folder holds files of two generations.
- A size or hash mismatch, an unsafe manifest, a 401 or a 403 fails the image
  and removes its staging. A 401 or a 404 from `content.php` gets one new
  grant, and a second 401 fails the image. The source also gets a new grant
  when the token expires in 120 seconds or less. A new grant with another
  generation or manifest pauses the pull and keeps the staging, and the next
  pass resumes from the staged files that still match.
- A failed pull records its generation in `riPullGeneration`. A link with
  `riAuto = 1` in state `failed` runs again only when the source lists
  another generation. **Pull now** runs it at any time. A cut pull is not a
  failure and runs again every pass.
- The address of a server cannot change while images are linked to it. An
  edit of the address of an unlinked server drops its confirmed pin and its
  token. The admin confirms the new pin and enters the token again.

### D10. Groups and hosts are a second slice

The #2497 reply of 2026-12-06 says step 3 also carries hosts and groups.
This design does it with the export and import that exist, and no new sync
engine:

- **Pull group** on a remote server fetches the source's group and its hosts
  through `GET /api/v1/group/export` and `GET /api/v1/host/export`, and runs
  the local class import. Names that exist are skipped, not overwritten, as
  the import does today.
- The token needs `group.view` and `host.view` in its scope as well.
- It is one-shot and manual. It has no subscription and no `riAuto`.
- `host/export` has no filter by group today. The slice adds one. Its brief
  settles the parameter.

This slice ships after D1 to D9.

**Amended 2026-12-23 (#3089): the export of source-owned records.** Pull group
stays as it is. The source also has a read-only export on `/api/v2`
(`/remote-export/...`, ADR 0050), with an origin ID on every page. **Apply
source export** on a paired server reads it. An admin starts it by hand, and
no schedule runs it. Its rules are in
`docs/development/remote-fog-manual-apply.md`.

- **What it sends.** Hosts, groups, MAC addresses, inventory and group
  memberships, with a closed list of fields. No password, token, key or agent credential is in it. The
  token scopes, the permissions and the sites of the token's user apply.
- **Only records that belong to this server.** `hostExportOrigin` and
  `groupExportOrigin` hold `local`, `imported` or `unknown`, and only `local`
  is sent. Native creation stores `local`, Pull group stores `imported`,
  and a file import stores `unknown` and tells the operator how to share it.
  A host restored from the recycle bin keeps its previous origin.
- **Existing hosts and groups.** The upgrade marks records identified by
  the audit trail as created by Pull group as `imported`. It marks other
  unclassified records `local` when audit retention is off and the audit
  tables provide evidence of completeness. A retention sweep, missing audit
  history, or gaps in the audit IDs leave the other records `unknown`.
  The Host and Group pages show the origin. A user with edit permission
  can confirm a selection of unknown records within their sites using
  **These belong to this server**.
- **A pending host is not sent**, and neither are its MAC addresses and its
  inventory. It waits for an administrator, so this server does not own it yet.
  A pending MAC address of an approved host is sent, with its flag.
- **`collectedAt` of an inventory is the time of the last hardware report**, by
  FOS or by the agent, also when the report has the values that are stored. The
  agent sends its hardware only when it changes or when the server asks. So an
  old time does not mean that the host is gone. The schema step empties the
  stored hash of each inventory block once, so the server asks each agent one
  time after the upgrade. A tag, a primary user and the firmware identity of a
  boot, a registration or an enrollment do not set it. Replace Existing Host
  clears it, because the hardware it belonged to is gone.
- **Not sent yet:** the inventory that this server collects for a host it pulled
  from another server. The host belongs to the other server, so the row needs
  that origin. A later version adds the origin server ID and the origin host ID
  to the row.

**The server ID is a new random value, not `FOG_UUID`.** `peerExportIdentity`
holds 128 random bits that the schema step makes once. `FOG_UUID` looks like
the same thing, and it is not:

- It is a setting, so an administrator can edit it. An origin ID that changes
  makes every record look like the record of a new server.
- `uniqid()` makes it. That is the clock, and it is no random value.
- The storage nodes read it, and it names the archive folders
  (`.chunks/fog-<ID>`). A cloned server needs a new origin ID, and a new
  `FOG_UUID` would cut it off from its archive.

The server ID identifies and does not authenticate. Trust stays with the
confirmed pin and the token (D5). So Apply source export keeps the pin with the
server ID, also after the pairing is deleted. Another certificate with a known
server ID gets the bindings of that ID only after an explicit confirmation, as
SSH does for a changed host key.

### Out of scope

These requests from #2497 are not in this design. The reply of 2026-12-06
declined them:

- automatic network detection and selection of a source;
- per-interface traffic rules and interface isolation checks;
- policy matrices per image and per server (`riAuto` is the one switch);
- bidirectional sync, and push;
- the offline readiness check.

Also out of scope: the post-init and post-download scripts (ADR 0047), and
send-side, per-image, or scheduled bandwidth limits. Snapins were out of scope
until the amendment of 2026-12-25 (#3089), which adds their source side. The
receiver side of a snapin pull is not built.

### Receive bandwidth

The receiver can set one optional receive limit per remote server in Kbps,
using the same unit as **Replication Bandwidth** for a storage node. Empty
or zero means unlimited. The T05 full-image pull used up to 93.2% of the
configured receive budget (#2331).

`ImagePull` applies the peer's budget to whole-file bodies, chunk ranges,
and their indexes. The peer pass shares one budget across its images and
requests, including retries. The rate is read at the start of each peer
pass. The catalog, grant, and manifest retain their normal request policy.

## Preconditions

A default install does nothing new. Every item below must be set before a
pull works. Each one fails with a message.

| Side | Precondition | Default | If it is missing |
|---|---|---|---|
| Source | `FOG_API_ENABLED` | on | The routes answer as any API call does with the API off. |
| Source | An API-only user whose role holds `imagetransfer.pull`, and a Bearer token scoped to it | none | The connect test answers 401 or 403. |
| Source | The image has **Allow remote pull** ticked | off | Not listed; the grant answers 404. |
| Source | The image is verified at its current generation on a node | not verified | `transferable: false`; the grant answers 409 `imagetransfer.not_verified`. |
| Source | That node has **Serve images over HTTPS** (`serveHttps`) and a pin | off | The grant answers 409 `imagetransfer.no_serving_node`. |
| Puller | It reaches the source's web URL over HTTPS | | Unreachable (D9). |
| Puller | It reaches the serving node's registered address on port 443 | | The pull fails with curl's connect error. |
| Puller | `remote.key` exists | made by the installer that ships this | The form refuses to store a token. |
| Puller | The master of the target group is on this machine | | The form refuses the group. |
| Puller | `.fog-pull` is on the same file system as the storage root | true on a default install | The image fails with the step 2 placement message. |
| Puller | The pull helper (step 2) is installed | installed | The image fails with the step 2 message. |

**The handshake, and its silent failure.** The source sends `manifest` in
the grant, and the puller must check it. If the puller skips the check, the
node is trusted for integrity and no error shows. The build's test serves a
manifest whose hash differs from the grant and expects the image to fail.

**The engine handshake, and its silent failure (#3577).** The puller sends
`engines` with every list and grant request. If it does not send `wim`, the
list has no WIM image and no error shows. The build's tests check the query of
each request.

## Trust-check hunks this design adds

| Function | What now passes that did not before |
|---|---|
| `ContentEndpoint::handle()`, Bearer path | A transfer token from `contentTransfers`, for its one image, generation and node, while its minting API token still passes (D4). Before, only a live task's token. |
| The grant route | A Bearer token that holds `imagetransfer.pull` mints a transfer token. This is a new credential path. |
| `Authorization` registry and `resolveApiPermission()` | `imagetransfer.pull`, a new node, required by both routes. |
| `ContentToken::nodeOffer()` | The offer checks, now reachable with no task. `_offer()` keeps its task checks first. |
| The puller's request code | A source's certificate, when it matches the pin the admin confirmed. |
| The **Allow remote pull** box (list, grant, `transferAllowed`) | Narrows: an image without the box is refused. Nothing new passes. |
| `Image::save()` (amended 2026-12-24, #3577) | A WIM image can have the **Allow remote pull** box ticked. Before, the save refused it. |
| `RouteImages::imageTransferList()` and `imageTransferGrant()` (amended 2026-12-24, #3577) | Narrows: a WIM image needs `wim` in `engines`. Nothing new passes. |
| `RouteImages::imageTransferList()` and `imageTransferGrant()` (amended 2026-12-24, #3592) | Narrows: an edition, an image that uses the WIM file of another image, is not listed. Its grant is the 404 of a missing image. Nothing new passes. |
| The image save path (UI and API), amended 2026-12-14 | Nothing new passes. It now refuses `isEnabled = 1` on a linked image while `riState` is `moving` or `riLastSuccess` is NULL. |
| `Authorization` registry, `remoteserver` node, with its sub map (amended 2026-12-14) | A new node, deny by default and seeded to no role. `*` holders have it. A user needs it for every sub of the Remote FOG Servers page. The maintainer approved it on 2026-12-14 ("yes, add the remoteserver permission"). |
| `RemoteServerManagement::pick()` (amended 2026-12-14) | Narrows: Pick needs `image.create` as well as `remoteserver.edit`. Approved with the node on 2026-12-14. |
| `RemoteServerManagement::confirmpin()` | The posted pin must equal `rsPendingPin`. No token is stored or sent before it. |
| `RemoteServerManagement::settoken()` | A token is stored only after a pinned 200 from the source. It is refused with no `remote.key`. |
| `FosTlsPin::remotePin()` | Reads the pin of a non-local certificate. It is the input of the first-use trust. It never speaks HTTP. |
| `ImagePullRemoteSource::request()`, and the list and grant calls in `RemotePull` | A certificate that matches the confirmed pin (list, grant) or the grant's pin (content). |
| `RemotePull::urlAllowed()`, `UrlGuard::addressClass()` | Narrows: https, no userinfo, no loopback, link-local or unspecified address. |
| `ImagePullRemoteSource::checkManifest()` | The manifest body must match the SHA-256 in the grant. |
| `RemotePull::localPathAllowed()`, `RemotePull::conflict()`, `RemotePull::localMaster()` | Narrow: a safe local folder, no overwrite of local work, a target on this machine. |
| `ImagePullRemoteSource::beforeMove()` | Locks the image files, disables the image, checks for tasks and for a local change (D7), and restores. |
| The child's `_staged()` (amended 2026-12-14) | Accepts a staged file when its sidecar path and size match the manifest and its SHA-256 matches. |
| `Authorization` registry and `resolveApiPermission()` (amended 2026-12-25, #3089) | `snapintransfer.pull`, a new node, required by both snapin routes. |
| `RouteSnapinTransfer::authorize()` (amended 2026-12-25, #3089) | A Bearer token whose scope names `snapintransfer.pull` lists the shared snapins and mints a grant. This is a new credential path. |
| `ContentEndpoint::_peerSnapin()` and `SnapinTransfer::check()` (amended 2026-12-25, #3089) | A `fogsnapin_` grant reads the one file it names, from the one node it names, while every check still passes. |
| `NodeReportOps`, `snapinTransferCheck` (amended 2026-12-25, #3089) | A signed node asks whether a grant is valid, and learns the file name, hash and size of a grant that names it. |
| `Snapin::save()` (amended 2026-12-25, #3089) | Narrows: a change of the box needs `snapin.edit`, and a new row is never shared. |
| `RecyclePolicy::RESTORE_AS` (amended 2026-12-25, #3089) | Narrows: a restored image or snapin is not shared. |
| `RemoteServerManagement::_setPullAll()` (amended 2026-12-29, #3089) | A user with `remoteserver.edit`, `image.create` and a storage group that they can see turns "Pull all images" on, or takes it over with a new token, pin or group. `remoteserver.edit` alone turns it off. The maintainer approved it on 2026-12-29. |
| `RemotePull::_assumePullAllUser()` (amended 2026-12-29, #3089) | The pull pass creates images as the user of the option, while that user still passes the checks of a pick. Before, the pass created none. |
| `RemoteServerManagement::settoken()` (amended 2026-12-29, #3089) | Narrows: refused when the address or the pin changed while the source answered. |
| `RemoteServerManagement::pickPost()` (amended 2026-12-29, #3089) | Narrows: refused when the address, the pin, the token or the storage group changed while the source answered. |
| `Authorization` registry and `resolveApiPermission()` (amended 2026-12-29, #3089) | `printercatalog.export`, a new node, required by the printer route. |
| `RouteAuth::peerToken()` (amended 2026-12-29, #3089) | The checks of `RouteSnapinTransfer::authorize()`, moved here for both peer routes: v1 only, HTTPS only, a Bearer token only, and the scope. Nothing new passes on the snapin routes. |
| `RemotePrinterCatalog::mayExport()` (amended 2026-12-29, #3089) | A Bearer token whose scope names `printercatalog.export` lists printers, while its owner holds that permission and `printer.view`. |
| `RemotePrinterCatalog::export()` (amended 2026-12-29, #3089) | The list holds only printers in the object scope of the token's owner. |
| `Authorization` page map (amended 2026-12-29, #3089) | `getremoteprinters`, `mapremoteprinter` and `unlinkremoteprinter` need `remoteserver.edit`. |
| `RemotePrinterCatalog::localPrinters()` and `links()` (amended 2026-12-29, #3089) | They need `printer.view`. A linked printer that the user may not see has no ID and no name. |
| `RemotePrinterCatalog::map()` and `unlink()` (amended 2026-12-29, #3089) | A user with `remoteserver.edit` and `printer.view` changes a link, and creates a printer with `printer.create`. Inside the transaction they check again the lock, the pairing, these permissions, the link that the user saw, and the scope of the old and the new local printer. The old one is checked before the posted link, so that the answer does not tell the ID of a hidden printer. A printer that the same call creates is not checked. |
| `RemotePrinterCatalog::goneLinks()` (amended 2026-12-29, #3089) | It lists a link whose source printer is gone, only when the user may see its local printer. |
| `RemotePrinterCatalog::checkReviewed()` (amended 2026-12-29, #3089) | Narrows: refused when the source server, the name or the type is not the one of the list, and for a type that this server does not know. |

## Paths around the checks

The design claims two properties: the serving node is not trusted for
integrity, and a token reads only the images that carry the **Allow remote pull** box
and that its owner may pull. Each path
below goes around one of them.

| Path | Gap | Decision for Tom |
|---|---|---|
| The first connect | The pin is trusted on first use. An admin who does not compare it with the source's page can confirm an attacker's pin. The token is not sent before the confirm, so the attacker gets the token only if the admin confirms the wrong pin. | Show both pins and require the confirm. No stronger check without a shared CA. |
| `*` holders | A role with `*` holds `imagetransfer.pull` on upgrade. A full-scope Bearer token of such an owner can mint grants, but only for an image with the **Allow remote pull** box ticked. | Accept. The box limits what the token reads. `*` already holds the SQL export and every storage password. Name it in the release notes. |
| A stolen portable server | Root on the puller has both the database and `remote.key`, so it has the token. | The source revokes the token. The docs say so. An expiry limits the window. |
| A leaked transfer token | It reads one generation of one image, from one node, for up to an hour, until the minting token is revoked. | Accept. Same shape as the task token. |
| A source admin | The source's admin controls what the grant names. A hostile source can serve a bad image with a matching manifest. | Accept. The puller's admin chose to trust that source. The image row shows where it came from. |

The legacy credentials (the `fog-api-token` pair, basic auth, a session)
cannot mint a grant. The grant route takes a Bearer token only (D3).

## Consequences

- The portable server in #2497 loads images with one click per image, and
  keeps them current with `riAuto` while it is connected.
- A local image is never changed by a pull unless the admin linked it, or
  "Pull all images" created it.
- With "Pull all images" on, the source decides how many images this server
  gets. A source that offers a deleted image under a new ID offers a new image,
  so the pass adds it again.
- A server that is turned off and on again resumes the option.
- New on the source: one table, one permission node, two routes, one public
  helper, one change to the `content.php` Bearer path.
- New on the puller: three tables, one key file, the pages, one pass, and a
  source seam in `ImagePull`.
- A new verification state, `pulling`, which every reader of
  `imageVerifications` must treat as not verified. `DeployPolicy` already
  treats any state but `verified` that way, and so does
  `ImageIntegrity::derive()`. The OpenAPI state enum is closed (ADR 0050
  §5), so the API reports `pulling` as `notverified`. The release notes
  name the state.
- A pull needs free space for the changed files of the new generation plus
  256 MiB, on the storage root of the target. This holds for the step 2 node
  pull as well (#2810). With less space, the pull fails with a message and
  changes nothing. A node that used to pull in place needs that space now.
  A recapture changes almost every file, so in practice the headroom is about
  the size of the largest image. The master already needs that headroom to
  capture the image. The rejected alternative for the node pull, in place
  with the node skipped for deploys while it pulls, needs no space, but it
  changes which node serves a host during every replication and is a deploy
  routing change. A nearly full node fails loud and keeps serving its old,
  whole copy, which is the safer failure.
- The image is disabled only during the move phase. A portable server that
  is unplugged mid-download keeps the old copy, enabled. One unplugged
  mid-move keeps the image disabled until the next pass finishes the moves.
- Each `content.php` request with a transfer token costs the
  `contentTransfers` lookup and the API token check.

## Slices

| Slice | Contents |
|---|---|
| 3a, source | `imagetransfer.pull`, the two routes and their v1-only dispatch, `contentTransfers`, `nodeOffer()`, the `content.php` Bearer change, the pin line on FOG Configuration, OpenAPI. |
| 3b, puller | `remote.key` in the installer, `remoteServers`, `remoteImages`, the pages, the `ImagePull` source seam, the `pulling` state, the one-sweep-per-root change, the pull pass. |
| 3c | D10, groups and hosts. |

3a and 3b ship in one release, because neither does anything alone. Each
slice ships with its docs (fog-docs `management/web/` and a `kb/reference/`
page).

## Alternatives considered

| Alternative | Why not |
|---|---|
| The node accepts the API token directly. | The long-lived token then reaches every serving node and its logs. The grant keeps it on the main server. |
| `image.view`, or a new action on `image`, authorizes the transfer. | `image.view` lets a reporting token download every image. A new action on `image` reaches every holder of `image.*` on upgrade. |
| A new sync engine for independent servers. | ADR 0046 says step 3 is replication pointed at a remote server. `ImagePull` already does the hard parts: the child, the chunks, the checks, the resume. |
| Push from the source. | It needs the source to hold the puller's credential, and it can forward an image the puller's admin did not ask for. |
| The source's path is used as is. | The recursive removal of extra files would then run on a folder that another install chose, such as `dev`. |
| Stage the changed files and move them in last. | **Chosen (amended 2026-12-14).** It needs space for the changed files only, plus 256 MiB, not twice the image. The first draft of this row was wrong: it priced a copy of the whole image. |
| Write in place and disable the image for the whole download. | Rejected (the original design). A cut pull leaves a disabled image with a mixed folder, which a portable server cannot repair offline. |
| Trust a public CA instead of a pin. | Most FOG servers use the installer's own CA. One rule for both cases is simpler, and a pin also stops a mis-issued public certificate. |
| Wait for ADR 0054 client credentials. | Not built. A scoped token works now, and a record can move to a client later. |
| Block capture on a linked image. | A new gate on capture. The comparison in D7 already stops a pull from overwriting local work. |
