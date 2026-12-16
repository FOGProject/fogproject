# A storage node changes its record only through the master

## Status

accepted, 2026-12-16, on the maintainer's approval of the plan for #2987. This
is part 1 of 2. This change adds the endpoint and the node client. Part 2
narrows the `fogstorage` grant on `nfsGroupMembers` and revokes the old grant
on upgrade.

This amends ADR 0059. It closes the two known gaps of ADR 0059 that name
#2987: the enrollment race and the baseline gate.

## Context

The `fogstorage` database user holds `INSERT, UPDATE` on `nfsGroupMembers`.
Every column of the node records is then writable from every node: the host
name (`ngmHostname`), the master flag (`ngmIsMasterNode`), the group
(`ngmGroupID`), the credentials (`ngmUser`, `ngmPass`), the TLS pin
(`ngmTlsPin`) and the key (`ngmKey`).

ADR 0059 checks who a node is by its source address and its key, and it reads
`ngmHostname`, `ngmIsMasterNode` and `ngmGroupID` to decide what a node may do.
A stolen node can rewrite those columns and then pass the checks. It can
enroll its key first for a record that has none, and it can make itself the
master of a group.

Three writers on a node need the table today:

- the installer, through `maintenance/create_update_node.php`: `newNode`,
  `nodePass` and `nodeIp`;
- `MasterPin`, which writes `ngmTlsPin`;
- `FOGReplicator::_stampCycle`, which writes `ngmSyncCycleStart` and
  `ngmSyncCycleEnd` (display only).

## Decisions

- **D1. `service/noderegister.php` is the only way a node registers.** The
  endpoint is `FOG\Net\NodeRegisterEndpoint`. It is a service endpoint, not a
  REST route. The body is JSON, `{"command": ..., "fields": {...}}`. The time
  must be within 300 seconds of the master's clock, and a nonce works once
  (`nodeReportNonces`).
- **D2. `newNode` and `nodePass` carry an HMAC.** The key is the storage
  password (`FOG_STORAGENODE_MYSQLPASS`), the proof `nodecert.php` takes. It
  covers the command, the path, the time, the nonce and the hash of the body.
  A node that has no record yet has no report key, so this is the only proof
  it can give. The nonce is stored with the marker `hmac:<source address>` in
  the existing `nrnFingerprint` column (`char(64)`, the marker is at most 50
  characters). No schema change.
  - `newNode`: the `ip` field equals the source address. A record at that
    address is a repeat, and it answers ok and changes nothing. The name is
    the posted one when it is a usable host name and free, else the address.
    The group is the posted one when it exists, else the lowest id.
    `ngmIsMasterNode` is never set. `ngmKey` and `ngmTlsPin` are never read
    from the request. Only the fields `registerNewNode` wrote before are
    written.
  - `nodePass`: only the records whose `ngmHostname` is the source address, and
    only `ngmUser` and `ngmPass`.
- **D3. `nodeIp` is signed with the report key.** The signature is the one
  `NodeReportEndpoint` takes (`NodeIdentity::lookup`, `verify`, `useNonce`).
  The storage password alone is refused with 403, because every node holds it.
  Only the records of the key's set at `oldip` move, and only `ngmHostname` and
  `ngmInterface` change. The new address is the source address, it is not a
  reserved or an IPv4-mapped address, and no other record holds it. A node
  that has no enrolled key cannot send it. The installer then says to change
  the address in Storage Management.
- **D4. `NodeReportEndpoint` gets a `pin` operation.** `MasterPin` on a storage
  node install sends the pin through the signed client (`ApiArchiveWrites::pin`)
  and no longer saves the record. The endpoint accepts it only for a record in
  the key's set, and only a value that has the shape of a pin. It writes the
  one column `ngmTlsPin`. The main server keeps its direct write.
- **D5. The installer script is the client on a node.** On a storage node
  install (`FOGService::onStorageNodeInstall()`),
  `create_update_node.php` sends `newNode`, `nodePass` and `nodeIp` to the main
  server through `FOG\Service\NodeRegisterClient`. The transport is the one of
  ADR 0059 (D7): https only, the pin of the main server, no redirect. The main
  server writes the database directly, as before.
- **D6. A 404 falls back for one release.** A 404 from the main server means
  that it is older than the node and has no endpoint. The script then writes
  the database directly, as before. Every other answer is final. A refusal, an
  error and an unreachable main server are reported as a failure, and never
  fall back. The endpoint never answers 404. The fallback ends with the next
  release.
- **D7. Every refusal is a specific 4xx with a JSON error and one log line.**
  No answer holds a stored password.
- **D8. The sync stamps stay a direct write.** Part 2 keeps `UPDATE
  (ngmSyncCycleStart, ngmSyncCycleEnd)` for `fogstorage`. The two columns are
  display only. A test refuses any other write of `nfsGroupMembers` in the
  node-side code. **Amended by ADR 0062 (#2988):** the stamps are the
  `syncCycle` operation of the node report. `fogstorage` keeps no write right
  on `nfsGroupMembers`, and the test refuses every database write in the
  node-side code.

## Known gaps

A stolen node can still:

- read the whole database, `SELECT` on every table (#2988);
- register a new record at its own address;
- change its own credentials and its own pin;
- set the sync stamps of any node;
- act as its own records (ADR 0059);
- write the tables #2988 moves;
- take the address of an offline node that was never enrolled, on the same
  segment, and enroll first;
- be trusted on first use again when an admin deletes a record and creates it
  again (ADR 0059).

Part 1 does not narrow the grant. Until part 2 ships, a node still holds
`INSERT, UPDATE` on the table, so the checks above bind the installer's
requests and not a stolen node.

## Consequences

- **Preconditions and their defaults.**
  - The main server serves https. Standard installs do. With http only, the
    registration is not sent, and the admin adds the node by hand.
  - `FOG_WEB_HOST` is the IP address of the main server (the installer
    default). A host name gets no pin, so the node fails the request with a
    message, and the admin adds the node by hand.
  - The node reaches the main server from its own address (no NAT). The
    endpoint compares the source address with the address in the request.
  - The clock of the node is within 300 seconds of the clock of the main
    server.
  - A main server that has no pin for its own key on its record gives the
    node no pin to check. The node then fails the request and says so.
- **Old and new.** A node that updates before its main server gets a 404 and
  writes the database directly, for one release (D6). A node on the old
  release, with a new main server, keeps its direct writes until part 2
  revokes them. After part 2, an old node cannot register, move or pin, and it
  logs the failure. The main server updates first.
- **No new setting.** No schema change.
- **OpenAPI.** `noderegister.php` is a service endpoint, as `nodereport.php`
  and `nodecert.php` are. No OpenAPI change.
- **Downstream.** FogApi gains no route class.
