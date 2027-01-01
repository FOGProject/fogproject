# A storage node reads the database through views without secrets

## Status

accepted, 2026-12-16, on the maintainer's approval of the plan for #2998. It
closes the "read the whole database" gap of ADR 0062 and the master-only
services issue #2999.

## Context

After ADR 0062 the `fogstorage` database user holds `SELECT` on the whole main
database and nothing else. One stolen node can still read every table. That
includes the FTP password and signing key of every other node (`ngmPass`,
`ngmKey`), the hash of every user password, the API tokens, and the settings
that hold secrets (the storage password, the snapin content secret, the shared
node signing key). The password of `fogstorage` is the same on every node.

A node needs the read for its daemons: replication, multicast, image verify,
the scheduler, the status page and `content.php`.

## Decision

- **D1. A shadow database `<db>_node` holds views.** There is one view for each
  table a node reads, with the same name and the same columns. A view is
  `ALGORITHM=MERGE`, `SQL SECURITY DEFINER`, and the definer is the master
  account. The node account needs no right on the main database.
- **D2. Secret columns read as an empty string.** `NodeReadSchema::MASK` lists
  them by table and column. `NodeReadSchema::SECRET_PATTERN` also masks any new
  column whose name looks like a secret, until someone exempts it with a reason
  (`EXEMPT`). The views of `globalSettings` keep only the rows in
  `NodeReadSchema::SETTINGS`. A setting that a node reads and must not hold is in
  `HELD` with a reason. Tables that hold credentials (`users`, `apiTokens`,
  `roles`) have no view.
- **D3. The master builds the views.** `NodeReadSchema::rebuild()` runs at the
  end of every schema deploy and after a plugin install or uninstall. It
  creates the database, creates or replaces each view from
  `information_schema`, and drops a view that is not in the list. A new column
  reaches the views on the next deploy.
- **D4. The installer grants and revokes.** The installer creates `<db>_node`,
  gives the master account all rights on it, and gives `fogstorage` `SELECT` on
  it. It revokes `SELECT` on `<db>` from `fogstorage` only after the views
  exist. A node config names `<db>_node` as `DATABASE_NAME`. If the connection
  cannot use `<db>_node` (an old main server: error 1049, or 1044 for an
  account with no right there, since MySQL does not tell such an account
  whether the database exists), or `<db>_node` holds no view yet, `PDODB`
  logs a warning and uses `<db>`. That
  works only while the grant on `<db>` lasts, so it hides nothing after the
  revoke. A main server on an external database whose account may not create
  `<db>_node` logs the refusal and deploys; the installer prints the grants.
- **D5. A node gets its few secrets from the main server.** The signed
  operation `nodeCreds` returns the signing key of the signing record (the main
  server makes it when the column is empty), its own snapin content key, and the
  FTP login of its push targets. It never returns the key or the content key of
  another record. The node caches the reply in
  `FOG_PKI_DIR/node-creds/creds.json`, mode 0600. Replication uses the cached
  target login. `BootFileMirror` uses `TFTP_FTP_USERNAME` and
  `TFTP_FTP_PASSWORD` for its own account. A 404 from an old main server leaves
  the node on the old reads.
- **D6. A node trusts its own key only.** On a node install
  `_nodeVerificationKeys()` returns the cached own keys, so a status call signed
  with the shared key or with another node's key fails.
- **D7. A node pull is signed with the puller key.** `ImagePullNodeSource`
  signs the request with the node EC identity (`X-FOG-Node-Sig`). The serving
  server reads the puller public key from `nodeIdentities`. A puller with an
  enrolled key can no longer be impersonated with the shared storage password.
  The old HMAC stays on the main server for a puller with no enrolled key, for
  one release.
- **D8. A snapin token is minted with a per-node key.**
  `Snapins::nodeContentKey()` derives it from the content secret and the record
  id. A token for node A fails on node B. The secret itself is held back from
  the views.
- **D9. Master-only services idle on a node.** The webhook sender, plugin
  runner, retention runner, network service runner, file deleter, image size
  scanner, snapin hash scanner and ping hosts set `FOGService::$masterOnly`. On
  a node install `run()` holds them idle with no database connection. The boot
  file probe and the remote image pass check `FOGService::isMainServer()`.
- **D10. A node asks the main server about a transfer grant.** The views hold
  no token, user or role table, so a node cannot run the check of an image
  transfer (ADR 0055). It sends the signed operation `transferCheck{token,
  image}`. The main server finds the unexpired grant, requires that its serving
  node is a record of the signing key, runs the check, and answers `allowed`.
  No answer is a denial. The installer fetches `nodeCreds` right after the
  report key is enrolled, so a new node holds its own key before its first
  daemon pass.
- **D11. A node record is valid without its password.** The view returns
  `ngmPass` as an empty string, so `StorageNode::isValid()` does not require
  `pass` on a node install (`NodeWrites::active()`); the main server still
  requires it. Without this, `Route::getItem('storagenode')` threw "No such
  route" for every record on a node, and the PXE boot and image verify of the
  node failed.
- **D12. The views cover the boot menu.** The tables of the PXE boot menu
  (`pxeMenu`, `pxeMenuPasswords`, `pxeMenuScopes`, `regProfiles`, since #3584
  `hardwareModelImageAssoc`, since #3148 `hardwareModelFirmwareMinimums`, and
  since #4477 `hardwareModels`, `hardwareModelRules`, `hardwareManufacturers`
  and `hardwareManufacturerAliases`, without the descriptions and the creators)
  and the MAC vendor table `oui` have views. `pxeMenuPasswords` returns `pmpHash` as an empty
  string: a node knows which items have a password and never verifies one.
  `pxeMenu` returns `pxeParams` as an empty string for an item that has a
  password, and for every item inside a protected submenu at any depth: the
  script is gated content, and the main server serves it.
- **D13. The allowlist holds the settings of the boot menu.** The node boot
  reads the kernel arguments, the init file, the menu timeouts and colors, and
  the registration switches (`SETTINGS`). A setting that is not in the list reads
  as absent on a node and takes its default. `node-boot-reads-views-db.test.php`
  fails when a boot, content or service read asks for an installer setting that
  is neither listed nor held. `TaskQueue::_moveUpload()` takes the login of the
  node from `TFTP_FTP_*` on a node, as `BootFileMirror` does.
- **D14. The view of `deletedObjects` holds deleted images and snapins only.**
  The archive sweep of a node keeps the archives of images in Recently Deleted
  (#3523). The view builds `doSnapshot` again from the saved `imageArchive`
  rows, the image ID and the image path. A copy that cannot be read stays
  unreadable, so the sweep stops. For a snapin, `doSnapshot` is empty.
  `doFilePath` and `doFileGroups` hold the image path or the snapin file, and
  the IDs of the storage groups. A node reads them before it sends or pulls
  files, so that a copy never replaces what a restore needs (#3834). The views
  of `images` and `snapins` show the same of a live item. The view returns
  `doName` as an empty string and `doDeletedBy` as NULL. The rest of the saved
  copy, and the rows of every other type, stay on the main server.

  The view has one column that the table does not have: `doNodePlaces`, always
  1. A view that an older main server made has no snapins and no `doFilePath`,
  and a read of it says that no entry needs the files. A node reads the marker
  with each list of entries. Without the marker the read fails, and the node
  copies no image and no snapin. The reason on the image page and in the
  Storage Sync overview says what to do. Update the main server first. If it
  is up to date, run its installer again, which makes the views again. A node
  that reads the main database, because there is no node database, goes on
  without the marker: it reads the table itself, which has every entry.

- **D15. A master confirms a managed replica file through a signed request.**
  The master uses its enrolled node identity over pinned HTTPS. It sends its
  image ID, the destination node ID and a relative file name. The destination
  checks the enrolled master and its registered source address. The master's
  group must hold the image, and the destination must be a node that this
  master copies the image to: a node of its own group, or the enabled master
  of another group of the image. An image with no storage group is refused, and
  so is a request during which a database read fails. The destination then
  resolves the local image pool. It returns the size and whole-file SHA-256
  from the same file. The file name is relative to the image folder. The name
  `.` means the image path itself, and only when that path is one file. The
  operation has its own access checks. The legacy status probes and signed
  pull operations keep their existing contracts.
  [Maintainer decision](https://github.com/FOGProject/fogproject/pull/3814#issuecomment-8073951061)

  FOGImageVerify computes the hash in the background. Until a result for the
  same placement and file identity (path, device, inode, size, mtime, ctime) is
  ready, the operation reports pending and the size that the file has now. The
  image generation is not part of that identity: the answer is about bytes, and
  the source compares them with its own generation. A file whose mtime or ctime
  is less than 60 seconds old is not hashed yet, because a write in the same
  second can leave both as they are. An mtime in the future is ignored. With a
  ctime in the future, the 60 seconds count from the first request for the file
  in that state.

  The source compares with its generation manifest when it has that file, and
  with its own cached hash otherwise. It reads its own file only when no answer
  is missing. While one file waits, nothing on the target is deleted or sent,
  also when the size of another file differs: a copy never holds the files of
  two versions while FOG waits (#4183). When every file has an answer, one pass
  replaces each file that differs. A file that differs and that the source
  or its storage account cannot read is a wait too. A file that exists only on the target is
  deleted without a hash, but not while another file waits. A
  source file that does not match its own manifest stops the pass for that
  target. A result that is not available prevents deletion and hand-back, and
  the log names the reason once for each image, node and pass.

  Upgrading the receiving node prepares `replica-hash/queue` and
  `replica-hash/results` under the FOG program directory. The web service
  writes requests to the queue and FOGImageVerify publishes results, once a
  minute and between two images of a pass. The worker applies
  `IMAGEVERIFYREADLIMIT` when reading a queued file. At most 1,000 requests
  wait for one image. The worker removes a request or a result that nobody
  asked for in 30 days, and one of an image or a node that is gone. During a
  rolling upgrade, a managed replica on a receiver without this operation
  remains unconfirmed, and it gets no new capture of an image that it already
  has until it is updated. Keep FOGImageVerify running on upgraded receivers so
  they can finish queued comparisons.

  The main server signs too, when it is the master of a group. On each run the
  installer makes its node key and enrolls it for the node records at each
  address of this machine (`maintenance/main_node_key.php`, ADR 0059 D9). So
  the record can hold another address than the one the installer uses (#4065). A
  record with a host name, or of an external node, gets no key. When that
  fails, the installer prints the reason, and the copies stay unconfirmed until
  a run that works.

### Archive move jobs

For #4436 the node obtains archive move work through the signed `archiveMove`
operation of [ADR 0059](0059-a-storage-node-reports-archive-results-with-its-own-key.md).
As with `syncNow`, the server assigns work within the signing key's acting set.
The result contains only the job identity, phase and inputs needed to do the
assigned work. A node cannot request the job of an unrelated node. The shared
SQL views continue to omit `imageMoveJobs`, and the main server alone commits
the resulting archive bindings.

## Gaps

A stolen node can still:

- read what the views hold: image, host, task and group rows, the settings in
  the allowlist, and its own `nodeCreds` reply (the FTP login of its push
  targets, which the replication needs);
- use the shared `fogstorage` password to read those views from another machine
  (the password is still the same on every node; the rights it holds are
  smaller);
- learn the key of its own record and the push target logins.

A node does not verify a menu item password or a Boot PIN: the hash tables
(`bootPins`, `bootPinFailures`) have no view and `pmpHash` is empty. Every
iPXE chain that carries a menu password (`param menupass<id>`), a login or a
Boot PIN goes to the main server (`${boot-url}/service`), which verifies it,
as the login chains already do (ADR 0062). The node never verifies them.

A node that never calls `nodeCreds` (an old main server) keeps the old reads.
On a first install the views do not exist when the grants run. The installer
leaves `SELECT` on `<db>` and prints the next step. After the first schema
deploy, run the installer again to revoke it.

## Consequences

- **Preconditions and their defaults.** The views exist only after the schema
  deploy of a main server that carries this change. The master account needs
  rights to create `<db>_node`; the installer grants them, and an external
  database admin runs the printed `CREATE DATABASE` and `GRANT` lines. Without
  them the views are missing, the node falls back to `<db>` with a warning, and
  `SELECT` on `<db>` stays.
- **Tests.** `node-boot-reads-views-db.test.php` (the boot menu, a deploy task,
  content.php and the service reads, run as the node account),
  `node-read-views-db.test.php` (a node account reads every path),
  `node-read-allowlist.test.php` (allowlist and masks),
  `node-creds-ownership-db.test.php`, `node-creds-cache.test.php`,
  `master-only-services.test.php`, `installer-node-views.test.php`.
