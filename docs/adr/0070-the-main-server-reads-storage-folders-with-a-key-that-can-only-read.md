# The main server reads the storage folders of a node with a key that can only read

## Status

accepted, 2026-12-26 (#3995). The maintainer chose a key that is dedicated to
reading. It builds on ADR 0059 (the key of a node) and ADR 0037 (keys are in
`/etc`). Nothing uses the key before the next step of #3995.

## Amended 2026-12-28 — `FOGSSH` checks the host key too

`FOGSSH` reads the saved host keys for the address of a storage node, and compares
the server that answers with them before it signs in. When none matches, the server
gets no password and no key signature.

- **A server is right when it has a reported key or a saved key.** The reported keys
  come from the node itself (D5) and count at each of its addresses. The saved keys
  are in `nodeSshKnownKeys`, and each counts for its own address and port only. Any
  other key is refused, until the installer of the node reports it or a user accepts
  it: a server that cannot report can have the address now, or share it.
- **A refused key is an offer, and an offer never counts.** It waits in the row of the
  address and port. For a node that reported its keys and has no saved key there, FOG
  makes a row with an empty key. That row lets no server in, and it stops no first
  contact and no report. When a right server answers, every offer for that address and
  port goes, on each of its records.
- **A server that reports no key is remembered.** A NAS cannot run the installer.
  After the first sign-in that worked, its key goes into `nodeSshKnownKeys`, for the
  node record and its address. The first contact itself is not checked. A report can
  arrive during that sign-in. So the save and the store of a report lock the same rows
  of `nodeIdentities`, and the second one sees the first. When the node has reported keys
  by then, FOG saves nothing and compares the server with them. When FOG cannot lock or
  read the rows, it ends the session.
- **A first report does not replace a remembered key.** The shared storage password
  is enough to enroll the first node key of a record. When the report has every
  remembered key, it is stored. When it lacks one, FOG stores nothing, and the first
  reported key waits on the page. The node sees no error. The remembered keys of every
  record at the same address and port count, because the reported keys would open the
  address for all of them. Only a key of an address and a port that its node still has
  can hold a report back.
- **A stored report deletes** the offers without a key, the saved keys that it has, and
  every row of an address that the node has no more. Another saved key stays: a server
  that shares the address can have it.
- **A storage node signs in only to itself.** It cannot read the saved keys, so it
  asks the database for none and writes none. At an IP address of its own interfaces it
  checks nothing, because the connection stays on the machine. At another address,
  such as an outside address behind NAT, and at a name, only its own host keys from
  `/etc/ssh` are right. With another key, or when it cannot read its own, it does not sign in.
- **The approval of another node key** empties the reported keys, and deletes the
  saved keys and the offers of that node. The next server at the address is a first
  contact then, or the new node key reports the keys that count. That is the same
  decision as "Accept new key", so it takes full access (`*`) too. FOG decides this with
  the row locked, so that no report comes between. Without reported keys the approval
  stays `storagenode.edit`, and a remembered key stays.
- **The pool reader still trusts only a reported key.** A remembered key came from
  the network, so it never goes into `niSshHostKeys`.
- **Two node records with one address:** the keys of both count. So the first report of
  one record is not compared with the keys that the other one reported. It needs a node
  key that this record accepts, and that takes the storage password.
- **The port counts, as in `known_hosts`.** An address with a port that is not 22 is
  saved as `[address]:port`. Reported keys are the keys of the machine, so they count
  for every port. But when a record of the address has this SSH port, only the
  records with this port count.
- **When the keys cannot be read, FOG does not sign in.** So between a code update
  and its schema step, FOG signs in to no node.
- **"Accept new key" on the storage node page** saves the offered key for its address
  and port, for every record that has the same offer there. It replaces the saved key
  of these rows. It does not change the reported keys: they still count beside it, so
  two servers that share an address both sign in after one accept. It takes full
  access (`*`), and only the key that the page shows. It writes an audit row. An offer
  for an address that the node has no more is not on the page, and an accept does not
  change it.
- **"Remove saved key"** deletes a saved key that counts beside the reported keys, for
  its address and port, on every record that has it there. The page lists these keys, also
  the ones of another record that shares the address. It has the same gates and the same
  audit type. It is there only when the reported keys of this node count at the address,
  because the address stays checked then. Without them the next server would be a first
  contact, which nobody checks. There a user replaces the key with "Accept new key".
- **The API has no such actions.** The safety is a person who compares the
  fingerprint with the one that the server shows. An API client would copy it from
  the answer into the next request. `approvekey` and `confirmpin` have none either.

## Context

A user who adds a storage pool must not type a UUID. So the main server has to
ask the node: is the folder there, on which disk, how much space is free, does it
belong to the storage account, and is it exported?

FOG has two ways to sign in to a node: `/etc/fog/ssh/fog_ssh_key`, and the stored
password. Both give a full shell, and `FOGSSH` does not check which machine
answers. That is too much for a page that only reads.

## Decision

- **D1. A second key pair, `/etc/fog/ssh/fog_pool_read_key`.** The installer makes
  it on the main server, once. It is ECDSA P-256, which FIPS mode allows too. The
  web user owns the private key, mode 0600. `ssh` refuses a key that it owns and
  that a group can read, so with the mode of the other key a service of root could
  not use it. The private key is never in the database, an export, an API answer
  or a log. `FOGSSH` never offers it.
- **D2. On a node the key starts one script and nothing else.** The line in
  `authorized_keys` of the storage account is
  `restrict,command="/opt/fog/bin/fog-pool-read" <key> fog-pool-read`. `restrict`
  stops a terminal, the agent, X11 and every tunnel, and an sshd that does not know
  the word refuses the key. The script and its folder belong to root.
- **D3. `fog-pool-read` answers one request, `pool-facts 1`.** It reads at most 32
  folders from its input, checks each against the pattern of the installer, and
  prints facts: the real path, the mount, the size, the owner, `dev`, the mount
  check files and the NFS export. It writes no file. Each folder has its own
  process and 5 seconds, because a dead disk can block a process for good. The next
  request sees the blocked process and starts no second one.
- **D4. A node trusts the key only with a signature.** It comes in the answer of
  `service/nodesshkey.php`, which the node asks today, as `poolKey` and `poolHmac`.
  The signed text starts with `poolkey`, so nobody can swap the two keys: the node
  gives a shell to the other one.
- **D5. The main server knows the SSH host keys of a node from the node itself.**
  The installer on the node sends them in a report that is signed with the approved
  node key (operation `sshHostKeys`, column `nodeIdentities.niSshHostKeys`). FOG
  never learns a host key from the network. The approval of another node key empties
  the column, and the write names the node key that signed, so a report of the old
  key that is still running stores nothing. With no host key there, the main server
  does not sign in.
- **D6. No fallback.** When the key does not work, the state is unknown. FOG does
  not use the password or the other key in its place.
- **D7. No line under a `ForceCommand`.** A `ForceCommand` in `sshd_config` wins
  over the command of a line. With `internal-sftp` there, this key would read and
  write files. So the installer removes the line, and says why. It does the same
  when `sshd -T` does not tell the settings, because there can be a `ForceCommand`
  then.

## What a stolen private key gives

For a folder that the thief names, on a node: whether it exists, its real path, its
size, its disk, its owner and its NFS export, and the home folder of the account. No
list of files, no file, no write, no other command and no tunnel. The node has no
list of allowed folders, because it does not know a pool that is about to be added.

## What this does not protect

- **The other key and the stored password still give a shell.** Since 2026-12-28 SSH
  checks the host key when one is saved. The first contact with a server that reports
  no key is not checked. Neither is an address that no node record has. That is also
  another spelling, such as a DNS name for a node that is saved by its IP address,
  and `FOG_TFTP_HOST` when it is not the address of a node. Only a user with full access can accept a changed key: it decides which server
  gets the password, as the address of the node does.
- **FTP replication sends the same password without a check** of the server.
- **The first node key of a record is accepted** with the shared storage password
  and the right source address (ADR 0059). The host keys are as good as that.
- **An sshd with `AcceptEnv *`** (not a default) lets the holder of the key set
  variables such as `BASH_ENV` or `LD_PRELOAD`. The login shell of the account gets
  them before the script starts, and the script cannot stop that. What they do
  depends on the shell: bash 5 on Fedora ignored `BASH_ENV` in a test.
- **A `ForceCommand` that an administrator adds later** wins until the installer
  runs again.
- **A `ForceCommand` under a `Match` for other addresses** is not found: the
  installer asks `sshd -T` with the address of the node itself.
- **The storage account can edit its own `authorized_keys`.** Who can do that has a
  shell as the account already.
- **Many requests for different folders of one dead disk** leave one blocked process
  for each folder, until the disk answers or the machine starts again.

## Consequences

- After an update, run the installer on the main server and then on each node. Until
  then the state of a node is unknown.
- The installer writes its line again on each run. A `from=` or another option that
  an administrator adds to that line is lost then.
- A new key: delete the pair, run the installer on the main server, then on each
  node. The same after `/etc/fog` is lost.
- A node with new SSH host keys is unknown until its installer runs. A node that was
  rebuilt also needs the approval of its new node key first.
- A FOG server that moves to a machine whose ext-ssh2 has no SHA-256 refuses the
  servers that it remembered with SHA-256. FOG cannot compare the keys there.
- A second web server has no key. FOG copies no private key.
- The uninstaller removes the line and the script. A node that is only deleted in
  FOG keeps the line until its own uninstall.

## Rejected

- **The stored password or `fog_ssh_key`.** A page that only reads would hold a full
  shell on each node.
- **`ssh-keyscan`, or trust in the first answer.** Whoever answers at the address of
  the node on that day would be the node from then on.
