# A storage node writes nothing to the database

## Status

accepted, 2026-12-16, on the maintainer's approval of the plan for #2988. It
completes the grant narrowing that ADR 0061 (#2987) left for part 2.

This amends ADR 0059 and ADR 0061. It closes the "Other node writes" gap of
ADR 0059. It replaces decision D8 of ADR 0061: the sync stamps are no longer a
direct write.

## Context

After #2974 and #2987 the `fogstorage` database user still held write rights
on 14 tables: `hosts`, `inventory`, `multicastSessions`,
`multicastSessionsAssoc`, `nfsGroupMembers`, `tasks`, `taskStates`, `taskLog`,
`snapinTasks`, `snapinJobs`, `imageVerifications`, `fileHashes`, `syncStates`
and `softwareCacheNodes`. The password of that user is the same on every node.
One stolen node could then change any task, any host and any verification
result.

Of those tables, a node's own code wrote only five: `imageVerifications`,
`fileHashes`, `syncStates`, `softwareCacheNodes` and `multicastSessions`
(with `multicastSessionsAssoc`, `tasks` and `taskLog` through
`MulticastSession::cancel()` and `complete()`), plus the two sync stamps of
`nfsGroupMembers` and, in the task scheduler, the sweeps and the scheduled
tasks. That list was incomplete. A node's web server also wrote: the snapin
download marked the snapin task, job and host task (`tasks`, `snapinJobs`,
`snapinTasks`); the boot menu of a site node bound the task to its storage
node and group, armed the boot (`taskBootIP`, `taskBootTime`,
`taskSecretsServed`) and recorded the host architecture and Secure Boot state
(`hosts`). These now go through the operations `snapinStart`, `taskBind`,
`bootArm` and `hostBoot` (D2, D3). The other rights were not used by any
other node code that this ADR found. A few boot-menu writes are still direct
and fail on a node: see "Known gaps".

## Decisions

- **D1. `fogstorage` holds `SELECT` on the whole database and nothing else.**
  The installer grants only `SELECT`, and on an upgrade it revokes every write
  right found on the 19 tables of `fogstorageStaleGrantTables` (the five
  archive tables of #2964, then the 14 above). It also revokes every privilege
  except `SELECT` that the account holds on the whole database: `ALL
  PRIVILEGES` is revoked whole and `SELECT` is granted again. The installer probe connects as
  `fogstorage` and reads `SHOW GRANTS FOR CURRENT_USER()`. It skips only when
  `SELECT` on the database is held and nothing is to be revoked. It writes no
  probe row. With an external database it changes no grant and prints the
  `REVOKE` lines and the `GRANT SELECT` line for the database admin.
- **D2. Every node write is an operation of the node report.**
  `FOG\Service\NodeReportClient` is the signed transport of ADR 0059
  (https only, the pin of the main server, no redirect). `ApiArchiveWrites`
  and the new `FOG\Service\NodeWrites` use it. A storage node install
  (`FOGService::onStorageNodeInstall()`) sends each write through
  `NodeWrites::route()`. Each manager has one routing point. The new
  operations are in `FOG\Net\NodeReportOps`: `verify` (ten kinds), `hashStore`
  and `hashForget`, `syncState`, `cacheNode` (`record`, `restamp`),
  `syncCycle`, and the multicast operations `mcClaim`, `mcRelease`, `mcState`,
  `mcStats`, `mcCancel` and `mcComplete`. `mcCancel` and `mcComplete` run
  `MulticastSession::cancel()` and `complete()` on the main server, with their
  task, task log and association changes. The web paths of a node use four
  more: `snapinStart` (the snapin download), `taskBind` (the task names the
  node that renders its boot menu), `bootArm` (`TaskBootArm::arm()`) and
  `hostBoot` (the architecture and the Secure Boot state of a booting host).
  An operation answers `ok` only when its write succeeded.
- **D3. The main server accepts a row only when the key may write it.** The
  acting set N is the node records the key is bound to.
  - The target rule, for a row about node T and the item it is about
    (`verify due`, `verify repairing`, `verify refused`, `verify unrefused`,
    `verify waiting`, `verify unwaiting`, `hashStore`, `hashForget`,
    `syncState`):
    T is in N, or a node of N is the enabled master of a group that holds T, or
    T is the enabled master of a group the item belongs to and a node of N is
    the enabled master of another group of the item. `hashStore`
    has no item, so the third part never applies to it. `hashForget` names the
    item, and in the third part the stored path must also be one of that item
    (#3443, 2026-12-23). That is exact for an image and a snapin. For a sync
    path the main server does not know the real base path on the target, so it
    looks for the item path anywhere in the stored path.
    The replicator is the one caller that reports for a node outside N. Its
    node pass copies to the nodes of a group it masters (the second part). Its
    group pass copies an item of its own group to the masters of the item's
    other groups (the third part). This is the rule since 2026-12-22.
  - `verify repairing` takes an optional boolean `count` (#4321). The
    replicator sends `false` with `IMAGEVERIFYREPAIR` off: the main server sets
    the copy to Pending, counts no attempt, answers `repair` false and writes no
    audit row. Without `count` the mark counts, as before. A value that is not a
    boolean is refused. With `IMAGEVERIFYREPAIR` off, the replicator sends
    `verify due` only while Image Verify is off.
    It also takes an optional boolean `ended` (#4439). `false` says that the
    last copy was interrupted: a mark on an open repair then counts no attempt.
    A copy that ended by itself counts, also one that ended with an error or a crash.
    Without `ended` the last copy ended by itself.
  - `verify refused` says why the replicator does not copy an image to a node
    (#3834). The node sends a reason code. The main server refuses a code that
    it does not know, and it makes the text, because every viewer of the image
    reads it. It takes the generation and the path from the image. It writes
    nothing when the copy on the target is confirmed (`copyConfirmed()`): a
    Failed row can stop the deploys from that node, and the word of another
    node is not enough for that. It leaves the verify row alone when a check
    found problems in the copy at this generation: without that result, the bad
    copy could be a source later. The reason then
    goes to the row of `verify waiting` (#4338), and `verify unrefused` removes
    it. The write of the verify row has both conditions, and it writes nothing
    when the row already says the same. An older node does not send the refusal
    of a copy with problems, and an older main server ignores it.
    It also takes an optional boolean `ended` (#4446). `false` says that the
    node stops a running copy to the target now: the main server then gives the
    attempt of an open repair back, and the repair ends. The node sends it only
    while there is such a repair. Without `ended` the count stays. A value that
    is not a boolean is refused.
  - `verify waiting` says that the newest copy of an image waits for a node,
    and why (#4190). The node sends a reason code here too, and the main server
    refuses a code that it does not know. The main server gives the row its
    times.
  - `verify record`, `demote`, `clearRequested` and `scheduled` accept nodes of
    N only: a node reads its own files (Image Verify, and the HTTPS pull).
  - `cacheNode` and `syncCycle` accept nodes of N only.
  - A multicast session is writable when its sender node is in N, or it has no
    sender and is pinned to a node of N. A session with no sender and no pin
    is nobody's: only `mcClaim` takes it. `mcClaim` is the conditional
    `UPDATE` of `MulticastSession::claimSender()`.
  - `snapinStart`: the snapin task is queued or in progress, and a group of
    its snapin holds a node of N. The main server runs
    `Snapins::markInProgress()`. When a node of N holds the snapin and the run
    has ended, the refusal carries `ended`. The node then answers the client
    401, as the main server does, and sends no file (#3447, 2026-12-23). With
    any other refusal, or no answer, the file streams. An older node ignores
    `ended`, and an older main server does not send it: the file streams.
  - `taskBind`: the node is in N and enabled, the task is active, and the
    node's group is a group of the task's image or the group the task names
    already. The main server sets the node and the group.
  - `bootArm`: the task is active and names a node of N, or is bindable to an
    enabled node of N. The node sends the task, the booting address, the
    new-boot flag and the host name for the log. The main server runs
    `TaskBootArm::arm()` and answers its result word. No secret crosses the
    wire in either direction. A refusal or no answer leaves the task unarmed,
    so a release of the FOS secrets sends nothing.
  - `hostBoot`: the architecture name and the Secure Boot word are checked
    against their enums, the host must exist, and the main server stamps the
    time. It is not tied to a task: a host that boots with no task still
    reports its architecture. Both values are advisory (ADR 0029), and any
    unauthenticated request to `boot.php` writes them today.
  - `ipxeLog`: the iPXE product record of a boot. The values are strings of 255
    bytes at most with no control byte. The main server takes the MAC from the
    host the node names (host 0 records none), so a node cannot invent one.
  - `hostMok`: the mok-pending record of a host. The certificate must be a
    SHA-256 fingerprint in its canonical form, the host must exist, and the
    main server stamps the time. A record that already confirms the same
    certificate stays, as in the menu. Advisory, as `hostBoot` is (ADR 0029).
  - `hostIdentity`: the firmware identity of a booting host. Every value must
    pass `SmbiosIdentity::storable()` unchanged. `create` makes the inventory
    row of a host that has none and is refused when a row exists. An update
    needs the row, and a serial or the asset tag fills an empty field only.
    The UUID and the memory fingerprint replace, as on the main server.
  - `bootToken`: `BootToken::issue()` for a hostless deploy (type 1) or
    multicast join (type 8, with its session). No task exists yet, so the rule
    is on what the task would use: the node is enabled and its group holds a
    node of N, the image is in that group, and a join names a session of that
    group and image. The main server saves the task, mints the token and
    answers the raw token once. It stores only the hash. The request carries
    the type, the image, the node, the session, the MAC, the menu user and the
    booting address. The answer carries the token and nothing else. The token
    goes on the kernel line to FOS, as it does when the main server renders
    the menu.
  - `syncNow` (#3848): the requests to copy a sync item now. A node cannot read
    their table, so `take` and `due` answer from it. `take` names source nodes
    and gets their active requests. The main server checks each request again
    first, and it notes that the node asked. `due` names target nodes and gets
    the item and the folder of each request that waits for a full hash. Every
    named node must be in N. `report` writes the state of one request: its
    source node is in N, and the target rule holds for its target and its
    item.
  - A menu action that follows a sign-in is not an operation. These are the
    five `Host::createImagePackage()` callers (the session create and join,
    the boot PIN deploy, the firmware tasking and Deploy Image) and the
    product key change (`keyset()`). The main server runs them only for an
    account that signed in on that request, and only the main server can
    check an account: after #2998 a node cannot read `users` or `apiTokens`.
    No operation forwards a password. Instead, a menu that a storage node
    renders sends each chain that leads to a login to the main server:
    `_bootChain()` writes `${boot-url}/service/ipxe/boot.php` (the main
    server's `FOG_WEB_HOST` and web root, in the scheme of the request, as
    the header of every menu sets it before a plugin can move the host)
    instead of the node's own URL. The client posts the account to the main
    server, which checks it (audited, by its normal path) and makes the
    tasking or the key change. The chains are the hidden menu login, the
    product key form, the session join, the boot PIN join and deploy, the
    image list of Deploy Image, and every menu item whose script holds a
    `login` or `read bootpin` line (`goto bootlogin`). A chain without a
    login (a plain menu fetch, Quick Registration launching FOS, the
    hostless deploy by `bootToken`) stays on the node. A menu that the main
    server renders is unchanged. `tests/node-side-code-writes-nothing.test.php`
    lists the callers as "main server only: login-gated, redirected" and
    refuses a new `createImagePackage()` call, or a call from another entry
    point. `tests/ipxe-login-chains-go-to-main-on-node.test.php` renders both
    ways.
  - Registration (`Registration.php`) is not an operation. It runs in
    `service/auto.register.php` and `service/man.hostexists.php`, which are
    FOS endpoints. FOS takes `web=` from the kernel line, and the line names
    the main server (`FosTlsPin`). No path of `boot.php` builds it.
  - Each operation checks its fields. An unknown field is refused.
  - A node sends no audit row (#3443). The main server writes the image
    integrity rows itself when it applies `verify record`, `verify repairing`
    and `baseline`. The replicator's `image.repair.failed` and
    `image.repair.nosource` have no operation, so on a node they are in its
    log only.
- **D4. A 404 falls back for one release (#2988).** A 404 from the main server
  means it is older than the node and has no `nodereport.php`. The write then
  goes to the database directly. Every other answer is final: a refusal or no
  answer writes nothing, and the log gets one line an hour for each operation.
  A site node that cannot claim a multicast session does not start
  `udp-sender`.
- **D5. A storage node runs no task writes in the scheduler.** On a storage
  node install `TaskScheduler` runs no sweep of tasks and fires no scheduled
  task. Sending wake-on-LAN packets is unchanged. The registry of hook event
  names (`HookManager`) is not written by a node either.
- **D6. File hashes are sent in batches.** `FileHashManager` holds the rows of
  one image on a node and sends them together (`FileHashCache::flush()` at the
  end of each image pull and of each replicator cycle, 50 rows at most per
  request, and at the end of the process). One shared manager holds the rows,
  so the long-running replicator sends them. A `hashForget` sends the held
  rows first.
- **D7. A test refuses any database write in the node-side code.**
  `tests/node-side-code-writes-nothing.test.php` replaces the
  `nfsGroupMembers` gate of #2987.

- **D8. The node's web server reads the node key.** The web-path writes
  (`bootArm`, `bootToken`, `snapinStart`, `taskBind`, `hostBoot`) run in the
  web server, not as root, so they sign with the same key. The installer sets
  the key to 0640 and its directory to 0750, both in the web user's primary
  group, on every run (`_nodeKeyWebReadable`). A break-in through the node's
  web server can then sign as that node. It could write these tables directly
  before this change, and the main server still accepts each operation only
  under the rules of D3. A second key for the web server, or a root signing
  service, was the other option. It lost because each adds an enrollment flow
  or a daemon for a small gain. Approved 2026-12-16.

## Known gaps

A stolen node can still:

- report a false verification result for its own copies;
- write hash and sync rows for its targets, and mark an image copy on a target
  as due for a check or as being repaired (the target rule above). A target is
  a node of a group it masters, or the master of another group of an item its
  own group holds;
- cancel and complete its own multicast sessions;
- bind an active task to itself, arm the boot of a task it serves, and record
  an architecture, a Secure Boot word, an iPXE product record, a mok-pending
  stamp or a firmware identity for any host (all advisory, and any request to
  `boot.php` can write them today);
- issue hostless deploy and join tasks for images of its own groups. The
  main server's own `boot.php` does the same for any client that passes the
  menu login or the boot PIN. A node never receives a token it did not ask
  for, and the main server keeps only the hash;
- send a client that signs in at its menu to itself. The sign-in chains of a
  node's menu go to the main server (D3), but the client posts the account in
  the scheme of its request. A node's `default.ipxe` that uses http sends the
  account to the main server over http. That is the path of the main server's
  own http netboot, and it is no worse than the menu of today. An older node
  keeps the old chains. A node of another group than the image (a network
  scope node) also fails closed on `bootToken`, and the machine boots without
  a token;
- register a new record at its own address, change its own credentials and its
  own pin (ADR 0061).

The read of the whole database is closed by ADR 0063 (#2998): a node reads
views that hold no secret, and its `SELECT` on the main database is revoked.

## Consequences

- **Preconditions and their defaults.**
  - The main server serves https. With http only, a node sends nothing and
    its writes are dropped with a log line.
  - `FOG_WEB_HOST` is the IP address of the main server (the installer
    default). A host name gets no pin, so the node cannot sign its reports.
  - The main server holds a pin for its own key on its record (ADR 0061).
  - The node key is enrolled (ADR 0059). A node that has no enrolled key
    reports nothing: its Image Verify, Storage Sync, software cache and
    multicast results are not recorded, with one log line an hour.
- **Upgrade order.** Update the main server first. A node that updates before
  its main server gets a 404 and writes the database directly for one release
  (D4), but the installer of that node has already revoked the write rights, so
  those writes fail and log. A node on the old release with a new main server
  keeps its direct writes until its own installer runs and revokes them; after
  that its writes fail and log. An old site node cannot start a multicast
  session after the revoke until it is updated, because it cannot claim the
  session.
- **Unit tests.** `node-report-writes-ownership.test.php` (each operation),
  `node-writes-route-through-master.test.php` (the routing and the 404),
  `task-scheduler-node-writes-nothing.test.php` and
  `fogstorage-revoke-archive-grants-db.test.php` (the revoke on a real
  database).
- **No schema change. No OpenAPI change.** `nodereport.php` is a service
  endpoint.
- **Downstream.** FogApi gains no route class.
