# Stored credentials are sealed under a key file that the database does not hold

## Status

accepted. Implemented by #3156. Written 2026-12-21.

## Context

FOG stores credentials that it must send to something else: an AD join
password, an LDAP bind password, a storage node login, the FTP and proxy
passwords. A hash cannot hold them. Until #3156 they sat in the database as
plain text, or as base64, which is not a protection. A copy of the database
(a backup, a dump posted to a forum, a restore on another box) gave every
password away.

Three FOG secrets already use a key file outside the database: the boot PIN
key, `webhook.key` and `remote.key`. Each is one purpose, one file, in
`secrets/` under `FOG_PKI_DIR` (`/etc/fog/pki/secrets/`). `PkiSecret` seals
and opens with those files.

## Decision

**D1. One key file for stored credentials: `secrets/stored.key`.** It has its
own file, because one purpose gets one key. Losing `webhook.key` must not stop
AD, LDAP and node logins. The installer makes it once in `createSSLCA()`
(`_ensureStoredSecretKey`, beside `_ensureRemoteKey`) and never replaces it.
`PkiSecret` never creates a key. Before it creates one, the installer warns
when the database holds the canary or a sealed value, because a new key then
orphans them.

**D2. The stored form is `fogsec1:<32 hex iv>|<hex blocks>`.** It is
`PkiSecret::seal('stored.key', base64_encode($plain))` with the `fogsec1:`
mark in front. The base64 wrap stops the NUL padding of the cipher from
changing a value that ends in white space. A strict base64 check on open
detects a wrong key, because CBC with no padding returns garbage, not an
error. A value that has the mark but not the whole shape is plain text.

The value is sealed verbatim. A legacy base64 value, or an `iv|cipher|key`
string, stays what it was inside the seal. Readers open first, then run the
old decoder.

**D3. A canary tells a missing key from a wrong key.** The setting
`FOG_STORED_SECRET_CHECK` holds a sealed known text. The key file reads and
the canary opens: the key is usable. The key reads and the canary does not
open: the key is another server's. With no canary yet, nothing was ever
sealed, and the key alone decides.

**D4. Reads fail closed.** A sealed value that does not open reads as `''`,
never as the ciphertext. It logs one line for each process, and the Dashboard
shows a warning. An AD join or an LDAP bind then refuses. It does not send
garbage to a domain controller.

**D5. Writes fall back to plain when the key is unusable.** A refused write
would break the machine paths: a legacy client that rotates its token, and a
generated secret that has no person to retry. The write stores the plain value
and logs a warning. The sweep (D7) seals it when the key is back. A sealed
value that this key does not open is refused on a write with "type it again",
while the key is usable.

**D6. What is sealed.** Core: `hosts.hostADPass`, `hostADPassLegacy`,
`hostProductKey`, `hostSecToken`, `hostSecTokenPrev`, `hostPubKey`;
`nfsGroupMembers.ngmPass`, `ngmKey`; the settings `FOG_TFTP_FTP_PASSWORD`,
`FOG_NFS_FTP_PASSWORD`, `FOG_AD_DEFAULT_PASSWORD`, `FOG_PROXY_PASSWORD`,
`FOG_DIRECTORY_BIND_PASSWORD`, `FOG_NODE_API_KEY`,
`FOG_AGENT_CONTENT_SECRET`, `FOG_API_ETAG_KEY`. A bundled plugin names its
sealed fields in `protected $sealedFields`, and the sweep finds them.

**D7. The named step `gh3156-seal-stored-secrets`** widens `hostADPass`,
`ngmPass` and `ngmKey` to TEXT, then runs `StoredSecret::sweep()`. The sweep
also runs at the end of every schema deploy and after every plugin
`installdb()`. It seals each plain value with an update that runs only on the
value it read, so two sweeps, or a sweep and a save, never overwrite each
other. A column too narrow for the sealed text keeps its plain value and logs
once. A missing or wrong key seals nothing and the step still succeeds,
because a failed step locks the UI.

**D8. What is not sealed, and why.**

| Secret | Why it is excluded |
|---|---|
| `FOG_STORAGENODE_MYSQLPASS` | The installer reads it with SQL on a node. It is the database password, and it is plain in every node's own config. Sealing it breaks the installer and protects nothing. |
| `users.uAPIToken` and `FOG_API_TOKEN` | Hashes since #3169 (`sha256:`), shown once. A hash holds no secret to seal. |
| `capone.cKey` | Not a credential. FOS posts the DMI value and FOG matches it with SQL equality. A random IV breaks the match. |
| `hosts.hostInfoKey` | Already a hash. SQL compares its sha256. |
| `FOG_NODE_SECRET` | Dropped by #3168. The WOL relay is signed with the per-node key. |
| Values sealed already | `wepSecretEnc`, `rsTokenCipher`, `fsValue` and `bpSecret` use the webhook, remote and boot PIN keys. |

## Consequences

- The key file is now as valuable as the passwords. Back up the whole
  `/etc/fog/pki/secrets/` folder, apart from the database dumps. A backup
  that holds both protects nothing.
- Restore `stored.key` before the dump is imported, or before the installer
  runs on a rebuilt server. If the installer already made a new key, replace
  it with the old one.
- Losing the key means every sealed password is typed again.
- A downgrade cannot read a sealed value. Restore a database backup from
  before the upgrade.
- A storage node never holds the key. The main server opens a value before
  `nodeCreds` sends it.
- The sealed text is longer than the plain text, so a column must be wide
  enough. A plugin widens its own sealed columns in its own `schema()` step.
