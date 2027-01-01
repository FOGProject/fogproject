# A storage node reports archive results with its own key

## Status

accepted, 2026-12-16, on the maintainer's approval of the plan for #2974. The
trust rules below are the maintainer's: a node key is trusted on first use, a
different key needs an admin, and a node may act only on rows of its own.

This amends ADR 0046, which gave a storage node a read path to the main
server. This ADR gives it a narrow write path, and it replaces the database
grants that #2964 added for the archive and the restore.

## Context

#2964 let a storage node write the archive and restore rows itself. The
`fogstorage` database user got `UPDATE (irState, irMessage, irChecked)` on
`imageRestore`, `UPDATE (iaState, iaBytes, iaPendingPath)` and `DELETE` on
`imageArchive`, `INSERT` and `DELETE` on `imageArchiveStats` and
`imageManifestFiles`, and `UPDATE (imageEnabled)` on `images`. One stolen node
could then enable any image, rewrite any manifest, and fail or move any
restore.

The node has no identity of its own today. `fogstorage` has `SELECT` on the
whole database, so every secret is readable from every node: the
`FOG_NODE_API_KEY`, the `FOG_STORAGENODE_MYSQLPASS` and each `ngmKey`. It also
holds `INSERT, UPDATE` on `nfsGroupMembers`, so a node can rewrite the host
name and the TLS pin of any node record. A check on the source address, or on
the pin, is only as strong as that table. The existing node calls (`nodecert.php`,
`nodesshkey.php`, the content endpoint) prove only that the caller knows the
storage password, and `validNodeSignature` signs the time and the URI, not the
body.

## Decisions

- **D1. The node has its own key.** The node installer makes an EC P-256
  key once, root-only (mode 0600), at `/etc/fog/pki/node/identity.key`. A key
  that exists is kept. The fingerprint is the SHA-256 of the DER public key, in
  lowercase hex.
- **D2. Enrollment rides on `nodecert.php`.** The request has `type=identity`.
  It carries the public key and the same HMAC (keyed on the storage password)
  as a certificate request, and the same source-address rule: the caller must
  match a registered node record. Every record at that address gets the key,
  as every record gets the web pin. The answer carries a MAC, so a node can tell
  who answered.
- **D3. Trust on first use, then an admin.** The first key for a node record is
  stored as approved. The same key again changes nothing. A different key is
  stored as the record's pending key and signs nothing. An admin approves it on
  the storage node page (the `Approve pending key` button, a POST with CSRF,
  `storagenode.edit`). The button posts the fingerprint that the page showed,
  so a key that arrived later is not approved by mistake. Changed 2026-12-28: when
  the node has reported its SSH host keys, the approval takes full access (`*`). It
  empties these keys, so it decides which server gets the storage password next
  (ADR 0070). Without reported keys it stays `storagenode.edit`.
- **D4. The master stores keys where `fogstorage` cannot write.** Table
  `nodeIdentities` (one row for each node record, with a foreign key to
  `nfsGroupMembers`, `ON DELETE CASCADE`) and `nodeReportNonces`. `fogstorage`
  gets no right on either table.
- **D5. The report is signed, with a body hash and a nonce.** The endpoint is
  `service/nodereport.php` (`FOG_MACHINE_REQUEST`, POST, JSON
  `{nodeIDs, ops}`). The headers are `X-FOG-Node-Key` (the fingerprint),
  `X-FOG-Node-Time`, `X-FOG-Node-Nonce` and `X-FOG-Node-Sig`: ECDSA over
  `nodereport LF POST LF <path> LF <time> LF <nonce> LF sha256hex(body)`.
  The time must be within 300 seconds of the master's clock. A nonce works
  once: the master keeps it until the request could no longer pass the time
  check. A body that changed, a stale time, a repeated nonce, an unknown key and
  a pending key are all refused with 401.
- **D6. The acting set is the records bound to the approved key.** The set is
  the node records the request names, cut to the ones the key is bound to. A
  request whose set is empty is refused with 403. A named record the key is not
  bound to is dropped from the set, so an operation on a row of that record is
  refused. Every operation is then checked against the master's own rows, in the
  states below, and each gets its own result. A repeated operation answers ok
  with no change.

  | Operation | The master requires |
  |---|---|
  | archived(id, bytes), broken(id) | the archive row's node is in the set; state `pending`. The master runs the trim itself |
  | brokenArchived(image, gen) | the owner is in the set; state `archived`; a restore of that generation is `running` |
  | drop(id) | the owner is in the set; state `deleting` |
  | stats | every named node is in the set |
  | restoreMove(id, from, to) | the archive's node is in the set; only queued to running, running to queued, running to placing, placing to running |
  | archiveMove{take, report} (#4436, 1.10) | `take` returns only work assigned by the main server to the signing key's acting set, as `syncNow` does. `report` advances only the assigned job's expected phase and work item. The main server derives the image, pools and generations from its rows. |
  | restoreFail(id) | the archive's node is in the set; the restore is open; the message is cut to 255 |
  | finishPlace(id, files, checked) | the restore is `placing`; the master takes the new image and its generation from its own rows; `manifest` needs the files to equal the source manifest; `ingest` is accepted only when the source has no manifest |
  | baseline(image, gen, files) | a node in the set is the enabled master of the group replication copies the image from (`ImageSource::sourceGroupID()`: the newest copy, else the primary group, else the lowest one); the newest copy is in place; the generation is the current one; no capture runs; it creates a manifest and never replaces one |

  A report about an archive on an additional pool must name that pool (`poolID`).
  A report without a pool is accepted only for an archive in the node's own
  folder. This stops a worker from settling a row of another pool.

- **D7. The node client uses the pinned master transport.** `ApiArchiveWrites`
  posts over https only, with the main server's key pinned (the pin that
  `BootFileMirror` uses) and no redirect. `ImageVerify` uses it when the
  install is a storage node. The main server keeps its own path unchanged
  (`DbArchiveWrites`). `failOrphans` and the trim run only on the main
  server. A `restoreMove` and a `finishPlace` go at once. The other results
  are held for the pass of one ftppath.
- **D8. The master unreachable changes nothing.** The node logs one line an
  hour. Each pass derives its work again from the `.done` files and the result
  files on the node disk, and the master answers a repeated report with ok, so
  no queue is needed.
- **D9. The main server has a key too.** Added 2026-12-25 for the signed file
  check (ADR 0063, D15). The installer runs `maintenance/main_node_key.php` as
  root on the main server, and it writes the database with no network request.
  It accepts only an address that is on an interface of this machine, and only
  node records that exist. D3 holds: a different key never replaces a trusted
  one. The key stays root-only (0600, in a 0700 folder). A key therefore does
  not mean "a storage node": the check of an archived deployment also asks if
  the record is this machine.

### Archive move

`archiveMove` uses the existing signed transport, timestamp and nonce checks.
It accepts a work result for the server-assigned job, phase and generation.
The main server checks ownership on each report. A repeated result for the same
work is idempotent and a stale or canceled assignment cannot advance a job.
A node can finish a local copy but cannot write an archive binding or choose a
pool. An old or unreachable node leaves the job waiting with a reason and the
operator can cancel it.

The main server locks the image first, then the job and its archive rows. It
rechecks the recorded source store, archived state, deploy holds and open
restores before committing the changed bindings with the job phase. Store
identity uses the existing resolver and the proof rules of
[ADR 0071](0071-each-image-store-has-an-id-in-a-file-that-fog-owns.md) and the
[ADR 0076](0076-an-image-store-is-an-object-and-nodes-are-attached-to-it.md).
Each copy runs in Image Verify's existing shared child slot and claims its
stores with the native archive ownership check. The signed work exchange keeps
the SQL view boundary from [ADR 0063](0063-a-storage-node-reads-the-database-through-views-without-secrets.md).
An access review is required before merge.

## Known gaps

- **The enrollment race.** A node that was never enrolled has no key to
  protect it. A stolen node can rewrite `ngmHostname` of that record (it holds
  `INSERT, UPDATE` on `nfsGroupMembers`) and enroll its own key first. #2987
  closes it, with a registration endpoint and a narrower `nfsGroupMembers`
  grant. ADR 0061 records the design.
- **The baseline gate trusts a column the node can write.** The `baseline`
  check reads `ngmIsMasterNode` and `ngmGroupID`, and `fogstorage` can still
  update both. Until #2987 narrows that grant (ADR 0061, part 2), a stolen
  enrolled node can make itself the master of a group and then write a first
  baseline for an image of that group.
- **One source address, one set of records.** The key binds to every node
  record at the source address of the request. Two machines behind one address
  share those records, and the first key to arrive binds to all of them.
- **A re-created node record is trusted on first use again.** A key row has a
  foreign key to the node record with `ON DELETE CASCADE`. When an admin
  deletes a node record and creates it again, the key row is gone, and the
  next key to arrive from that address is approved at once.
- **Other node writes.** `imageVerifications`, `fileHashes`, `syncStates`,
  `softwareCacheNodes`, `hosts`, `inventory`, `tasks`, `taskStates`,
  `taskLog`, `snapinTasks`, `snapinJobs`, `multicastSessions`,
  `multicastSessionsAssoc` and `nfsGroupMembers` stay direct database
  writes, and `fogstorage` keeps `SELECT` on the whole database. #2988 moves
  them to the same endpoint (ADR 0062, which closes this gap). This ADR changes
  the archive and restore rows only.
- **A node can lie about its own bytes.** The master checks who may report and
  what a row may become. It cannot check the bytes on the node disk. A node
  can report a wrong size for an archive of its own, or `ingest` files for a
  source that has no manifest. It can not touch another node's rows, enable an
  image that no `placing` restore of its own produced, or replace a manifest.
- **A key the master did not see made.** The first key is trusted. An admin who
  wants to check it compares the fingerprint on the storage node page with the
  one on the node (`openssl pkey -in /etc/fog/pki/node/identity.key -pubout
  -outform DER | openssl dgst -sha256`).
- **The five #2964 grants are revoked.** The installer no longer grants them.
  On an update it reads `SHOW GRANTS` for `fogstorage` and revokes only the
  rights it finds on `imageRestore`, `imageArchive`, `imageArchiveStats`,
  `imageManifestFiles` and `images`. With an external database it changes no
  grant and prints the `REVOKE` lines for the database admin.

## Consequences

- **Default install.** A node that has no enrolled key reports nothing. The
  archive and the restore of that node wait with no error until the installer
  has enrolled its key. The main server keeps archiving and restoring as before.
  A node that updates before its master gets a 404 from `nodereport.php` and
  idles. Nothing is lost, because each pass derives its work again.
- **No new setting.** The endpoint needs the pin of the main server (the same
  condition as the boot file mirror), the storage password and a registered
  node record.
- **Preconditions.** A node reports only when all of these hold: the main
  server serves HTTPS (not install mode http-only); `FOG_WEB_HOST` is an IP
  address; the master node record carries its TLS pin; and the node is
  enrolled. After the revoke, a node that fails one of them archives and
  restores nothing, and logs one line an hour. There is no direct database
  fallback.
- **Schema.** Named step `gh2974-node-identities` adds `nodeIdentities` and
  `nodeReportNonces`. A deleted node record takes its key (ADR 0031).
- **OpenAPI.** `nodereport.php` and `nodecert.php` are service endpoints, not
  REST routes. No OpenAPI change.
- **Downstream.** FogApi gains no route class.
