# Each image store has an ID in a file that FOG owns

## Status

accepted, 2026-12-29 (#4177). The maintainer chose a file of its own that FOG always
controls, not text in `.mntcheck`. It builds on #4176, which compares image paths.

## Context

Two storage nodes can mount one folder of a NAS. FOG compared the address of the node
and the text of the path, so with another mount depth it saw two folders, and a delete on
one node removed the images of the other. A NAS gives no ID that a node can trust: the
file system UUID of a network mount is empty, and the NFS file system ID is not unique.

## Decision

- **The ID is 32 hex characters in `.fog-store-id`,** in the root of the image store. FOG
  replaces any other text in the file. A second copy is in `.fog-store-id.copy`, also in the
  root: a capture client can write in `dev`, but not there.
- **`.mntcheck` stays the proof that the disk is mounted.** FOG makes no ID without it, and
  never writes it.
- **The table `imageStorePlaces`** holds which ID FOG read at which folder of which node.
- **The ID only adds reasons to keep files.** It never allows a delete that the path check
  refuses. When the ID and the path say different things, the files stay.
- **A folder that shows no ID, or another one, is "possibly not mounted".** Below a share that
  is off lies a local folder, and it can have an ID of its own. So FOG never replaces a record
  by itself. A person with full access does that with "Use as a new image store".
- **FOG writes a lost ID again only with proof:** the second copy has it, and each other place
  on record sees a file that FOG makes in this folder. Any doubt means that nothing is written.
- **A share can go or come between any two steps.** So FOG writes through one open file, and
  first proves with a random text that the open file is the one at the path.
- **A node that hangs holds a delete, a node that is off does not.** A hang says that the disk
  can be there. A node that is off was no reason to wait before, and one dead node must not stop
  every delete. A folder or a node that hung is asked again after 10 minutes.
- **A save is refused (409) only with proof** that two storage groups use one store: the same ID,
  and a file that one node makes and the other sees. The check runs before a database
  transaction, never inside one. The installer is not refused.

## Rejected

- **The ID in `.mntcheck`.** People and other tools make that file, and FOS reads it.
- **The file system UUID or the NFS ID.** Empty or not unique for a network mount.
- **A repair without the second copy, or from the time of `.mntcheck`.** `rsync -a` keeps the time,
  and two paths of one machine show the same local folder. Both lost an image in a test.
- **An automatic new record after some days.** Time proves nothing: a share can be off for weeks.

## Consequences

- A delete can wait: while a node or a mount hangs, and up to 10 minutes after it answers again.
- A lost ID stays lost while a node on record is off, gone, or has a new disk. The page and the log
  name that node.
- A store that is off before FOG read it the first time gets an ID for its local folder. The path
  check still applies.
- Two mount points that lead to one local folder look like one store.
- Only the main server writes `imageStorePlaces`. A storage node reads it without the IDs
  (ADR 0076).
