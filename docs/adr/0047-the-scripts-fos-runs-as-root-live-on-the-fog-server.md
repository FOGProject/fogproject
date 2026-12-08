# The scripts FOS runs as root live on the FOG server

## Status

accepted, 2026-12-08

## Context

FOS runs two script trees as root. The post-init tree runs at the start of
every task, before any check. The post-download tree runs after a deploy.
Both trees lived on the storage nodes, in the share:
`<store>/dev/postinitscripts/` and `<store>/postdownloadscripts/`.

A share is not a safe place for them:

- `<store>/dev` is exported read-write to every client, and `all_squash`
  maps each client to the storage account. A write over NFS acts as that
  account.
- The storage account owns `<store>`. Its FTP or SFTP login writes
  everything it owns, and it can rename any entry in `<store>`.
- A capture mounts `dev/`, so the export stays read-write.

So any host that reaches a share can change a script that FOS runs as root.
Moving the folders inside `<store>` does not help: the storage account owns
`<store>`.

The editor (`StorageScripts`) wrote the scripts over SFTP to the master node
of a group. Storage Sync copied them to the other groups and nodes. #2545 fetches
both trees from the task's storage node over HTTPS, for a unicast HTTPS
deploy only. No taskless boot, capture or non-image task uses it.

## Decision

**The FOG server holds every script set. FOS fetches both trees from the FOG
server on every boot. FOS never reads a script from a share.**

- **The script store.** `${fogprogramdir}/fos-scripts/` (default
  `/opt/fog/fos-scripts/`) holds one set per storage group:
  `<groupID>/postinit/` and `<groupID>/postdownload/`. It is owned by
  `root:${apacheuser}`, mode 2770. The web tier writes the leaf folders. This
  adds no trust: the web tier already controls FOS through the `hostinfo.php`
  reply. The storage account has no access. The folder is outside the web
  root, every ftppath, every NFS export and the TFTP root.
- **One set per storage group, as before.** The two built-in Storage Sync
  items stay, and their group association decides which groups share a set.
  A group that is associated with an item that has a primary group uses the
  primary group's set. Every other group uses its own set
  (`FosScriptStore::effectiveGroup()`). The replicator skips the two items.
  Nothing about the scripts is copied.
- **The endpoint.** `service/fosscripts.php` lists a tree
  (`op=scripts`) and sends one file (`op=script`). The listing holds the path,
  the size and the sha256 of each file. It enforces the caps: 1000 files,
  16 MiB per file, 64 MiB per tree. A group with an empty set, and `group=0`,
  get a 200 with an empty list. A group that is not imported gets 503.
- **The boot argument.** `fosscripts=<storage group id>` goes on every FOS
  kernel line that carries `storage=`, and in the `hostinfo.php` reply. The
  id is the group of the node in `storage=`.
- **FOS checks every file.** FOS fetches both trees through
  `fog.curl --strict`, checks each size and sha256 against the listing, and
  fails the task on any failure. With an `https` `web=`, `--strict` accepts
  only a pinned key (`fogpin=`) or a verified chain, and never uses `-k`
  without a pin. With an `http` `web=`, FOS fetches over plain HTTP with the
  same size and sha256 checks. It does not read the share, because the editor
  writes only the store, so a share read would run stale scripts. Plain HTTP
  gives no check of who serves the scripts.
- **The upgrade import.** `import_fos_scripts.php` runs once, at the upgrade.
  It is the only code that reads a share. It reads the copy that FOS ran
  before, over SFTP as the storage account, and writes it into the store. It
  never changes or deletes the share copy. A group that fails to import stays
  not imported, and every boot that uses it fails until the import succeeds.
  The editor offers **Import from the master node** for such a group.
- **The editor writes the store.** It opens no SFTP connection.
- **#2545's script operations are removed** from `content.php`. No released
  FOS calls them.

## Consequences

- A host that writes to a share changes nothing that a new FOS runs as root.
- **An older FOS ignores `fosscripts=` and keeps reading the share.** It runs
  the old copy, and any host that reaches the share can still change it. The
  fix protects only a client that boots the new FOS. The installer downloads
  the latest FOS, so this stays open only where an admin pins an older init,
  ships a custom init, or the FOS download failed.
- A new FOS on an older FOG server gets no `fosscripts=` and reads the share
  as before.
- **Paths around the property.** Each is known and accepted:
  - Whoever rewrites the boot menu (an on-path change of an HTTP iPXE fetch, a
    DHCP or TFTP spoof) can strip `fosscripts=`. That party already runs
    commands in FOS through the kernel-line `eval` and can set `web=`.
  - An `http` `web=` has no key to pin or verify.
  - FOS in insecure TLS mode refuses the script fetch, but the
    `hostinfo.php` reply on that boot is still unauthenticated.
  - The upgrade import takes the copy that ran before. A copy that was
    changed before the upgrade is imported. The import report marks each file
    that differs from its last editor save.
  - The import's SFTP read cannot refuse to follow a link between `lstat`
    and read.
  - The web tier, and a user with `postdownload.edit`, can write the store.
    Root on the FOG server can too.
  - An admin script that runs a file from a share gives up the protection.
    The docs warn.
- Read access to the scripts is unchanged: `fosscripts.php` serves both trees
  with no token. A taskless boot has no task token, and a token on a kernel
  line that anyone can request would be no token. Integrity comes from the
  channel to the FOG server, and from the checks FOS makes.
- Admins can no longer add helper files over FTP. They copy them as root into
  `fos-scripts/<id>/`, or edit top-level files in the editor.
- A set over the caps fails the boot. NFS had no cap.
- `/imagesinit` is no longer a mounted share during post-init.
- A server migration copies `/opt/fog/fos-scripts/`, not only `/images`.

## Alternatives rejected

| Alternative | Why rejected |
|---|---|
| Move the scripts to another folder in `<store>` | The storage account owns `<store>` and can rename any entry in it. A capture still mounts `dev/`. |
| Export `dev/` read-only | A capture writes its image into `dev/`. FTP or SFTP as the storage account still writes both trees. |
| Keep the scripts on the nodes in a root-owned folder, filled by a root pull service (ADR 0046 step 2) | It needs a new root channel and service on every node. FOS has a node pin only on an HTTPS deploy, so captures, non-image tasks and taskless boots would need new pins. |
| Leave the scripts writable and sign them, or put their digest in the `hostinfo.php` reply | A taskless boot gets no `hostinfo.php` reply. With fail closed, junk written to a share stops every boot on that node. |
| Keep the scripts in the database | A tree holds helper files up to 16 MiB each. Admins add helper files by hand, and a database store needs an upload UI for that. |
