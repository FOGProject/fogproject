# A storage node writes nothing to the database

## Status

accepted, 2026-12-16, on the maintainer's approval of the plan for #2988. It
completes the grant narrowing that ADR 0060 (#2987) left for part 2.

This amends ADR 0059 and ADR 0060. It closes the "Other node writes" gap of
ADR 0059. It replaces decision D8 of ADR 0060: the sync stamps are no longer a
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
tasks. The other rights were never used by node code.

## Decisions

- **D1. `fogstorage` holds `SELECT` on the whole database and nothing else.**
  The installer grants only `SELECT`, and on an upgrade it revokes every write
  right found on the 19 tables of `fogstorageStaleGrantTables` (the five
  archive tables of #2964, then the 14 above). The installer probe connects as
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
  operations are in `FOG\Net\NodeReportOps`: `verify` (six kinds), `hashStore`
  and `hashForget`, `syncState`, `cacheNode` (`record`, `restamp`),
  `syncCycle`, and the multicast operations `mcClaim`, `mcRelease`, `mcState`,
  `mcStats`, `mcCancel` and `mcComplete`. `mcCancel` and `mcComplete` run
  `MulticastSession::cancel()` and `complete()` on the main server, with their
  task, task log and association changes.
- **D3. The main server accepts a row only when the key may write it.** The
  acting set N is the node records the key is bound to.
  - The target rule, for a row about node T and the item it is about
    (`verify`, `hashStore`, `hashForget`, `syncState`): T is in N, or a node of
    N is the enabled master of a group that holds T, or T is the enabled master
    of a group the item belongs to. `hashStore` and `hashForget` have no item,
    so the third part never applies to them.
  - `cacheNode` and `syncCycle` accept nodes of N only. `verify scheduled`
    names nodes of N only.
  - A multicast session is writable when its sender node is in N, or it has no
    sender and is pinned to a node of N or to none. `mcClaim` is the
    conditional `UPDATE` of `MulticastSession::claimSender()`.
  - Each operation checks its fields. An unknown field is refused.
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
  end of the image, 50 rows at most per request, and at the end of the
  process). A `hashForget` sends the held rows first.
- **D7. A test refuses any database write in the node-side code.**
  `tests/node-side-code-writes-nothing.test.php` replaces the
  `nfsGroupMembers` gate of #2987.

## Known gaps

A stolen node can still:

- read the whole database, `SELECT` on every table, including the `ngmPass` of
  other nodes (#2998);
- report a false verification result for its own copies;
- write hash and sync rows for its targets (the target rule above);
- cancel and complete its own multicast sessions;
- register a new record at its own address, change its own credentials and its
  own pin (ADR 0060).

`SELECT` on the database stays for 1.8. The `globalSettings` table holds
secrets beside ordinary settings, so narrowing the read needs a node settings
operation and a per-table `SELECT`. #2998 tracks it.

## Consequences

- **Preconditions and their defaults.**
  - The main server serves https. With http only, a node sends nothing and
    its writes are dropped with a log line.
  - `FOG_WEB_HOST` is the IP address of the main server (the installer
    default). A host name gets no pin, so the node cannot sign its reports.
  - The main server holds a pin for its own key on its record (ADR 0060).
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
