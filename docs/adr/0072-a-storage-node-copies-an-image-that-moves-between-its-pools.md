# A storage node copies an image that moves between its pools

## Status

accepted, 2026-12-29 (#3128). It builds on ADR 0070, which reads the pools, and on ADR 0071,
which says who else uses an image store.

## Context

An admin moves the current files of one image to another storage pool of the same node. An image
can have hundreds of GB, and for a time the old folder can be its only copy. The first version
read and wrote each file over SFTP from the main server. So each byte crossed the network about
nine times, and FOGFileDeleter waited for the whole copy.

## Decision

- **The node copies with one background program, `fog-image-move`.** The main server starts it
  over SSH, with the account of the node record. The copy goes on when the session or the main
  server ends. A lock file says whether it runs.
- **The main server decides everything else.** It checks the pools, both file lists and the
  generation, makes both renames of an image folder, and deletes the old files. From the node it
  takes only a token that must be equal, and three words from fixed lists.
- **No path and no name is an argument of the program.** The only argument is the token of the
  job. The paths are in a plan file, in base64.
- **The program writes and deletes only in the private folder of its job,**
  `.chunks/fog-<ID>/move/<token>-new` in the new pool.
- **FOG renames or deletes an old folder only when the new folder is right.** The look, the mark
  and the delete are one step under the lock of the image files. The old folder first gets a
  private name, so a late writer at the old path never loses a file to the delete.
- **A right list is not enough.** A mount can show the old folder at the new place, and a dead
  disk can answer from memory. So before the old folder gets its private name, and again before
  each delete, FOG looks for mounts under both names of each pool and writes to the new pool.
  Before a delete, the new and the old folder must also have different inodes. If a check fails,
  the job waits, and the text says that the old files can be the only copy.
- **The private folder must have the recorded files before the first delete.** If not, a writer
  still used it, and FOG keeps it.
- **A late answer changes nothing.** FOG finds a rename that was done after a lost session. The
  program does nothing when its job has a result.
- **A cause that goes away makes the job wait.** A node that does not answer never ends a job.
- **A cause that stays ends the job, and the old files stay.** FOG names their folder in the log
  and in the audit. When the node refuses the rename of the old folder, nobody can tell which of
  the two it is. So FOG checks all again and tries again, and keeps the old files after five
  refusals in a row.
- **Whoever can start a move sees its job.** The offer, the start and the view have one rule: the
  user can see the storage node and each storage group of the image. The reason of a wait names no
  other image and no other node. The log of the service names them.
- **A cancel changes no file.** It works with the node off, and it names each folder that can stay.
- **The fence goes down with the switch.** So deploys use the new pool at once. The job itself
  refuses an image delete, a new path, an engine change and a second move until it ends.

## Rejected

- **A copy over SFTP from the main server.** Slow, and it stops the file delete service.
- **The file delete queue for the old folder.** It deletes at the image path, and it does not look
  at the new folder.
- **A look in `/proc` for a transfer that reads the old folder.** In a test, a running
  `lftp mirror -R` removed no file of its target when its source got another name.
- **The device number of a pool as its identity.** A restart can change it. FOG uses the UUID.
- **The change time of a file in the list.** A FOG installation changes the owner of all files.

## Consequences

- A storage node needs the FOG installer of this release before a move.
- A copy that is stopped starts from the beginning. After three starts the move fails.
- A server that ends its user processes at the end of a session (`KillUserProcesses=yes`) stops
  each copy.
- Old files can stay on the disk. FOG never looks for them later. The removal of the pool names
  the private folders that are left.
