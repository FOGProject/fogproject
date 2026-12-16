# The newest copy is the replication source

## Status

accepted, 2026-12-16, for #2961. The maintainer rejected the first idea, which
made the capturing site's group the primary group. That change moves unscoped
and group deploys to the branch. The primary group stays where it is. D6 is
revised the same day: the branch is a temporary sender.

## Context

A capture used to go to the primary group's master only. A host at a branch
site uploaded across the WAN. Sending the capture to the site master is the
fix. The replicator then has a new question: which group holds the newest
files? Replication mirrors one way and deletes, so a copy from the wrong group
overwrites a new capture with old files.

## Decisions

- **D1. A flag on the association row.** `imageGroupAssoc.igaNewest`
  (`tinyint(1) NOT NULL DEFAULT 0`), field `newest` on `ImageAssociation`. One
  row per image holds it. Code enforces that, not an index. The flag has two
  values that both mean "holds the newest copy": 1 (landed) and 2 (landing,
  see D4). 0 means no. The flag leaves
  with its row: removing the image from the group deletes it, and deleting the
  group cascades. Adding the group again does not bring it back. The field is
  server-owned (`Route::$serverOwnedFields`), so the API and a CSV import
  refuse a write.
- **D2. The source group.** The source is the group with `igaNewest >= 1`, else
  the primary group. Changing the primary group writes nothing. A capture that
  lands in the primary group clears every flag. A capture that lands in
  another group of the image flags that row. A capture on a node whose group
  the image lacks (a Location plugin node) changes no flag, and the run is
  marked PARTIAL. Snapins and sync paths keep the primary group.
- **D3. A pending capture is derived.** No stored state. A CAPTURE or
  CAPTURE_DEBUG task for the image in a queued, checked-in or in-progress
  state, whose member node is in group X, means a capture is pending into X.
  The key is the node, not `task.storagegroupID`. It stops only pushes into X
  for that image. A cancel, a failure, a timeout or a delete lifts it.
- **D4. Landing is one transaction.** `TaskQueue::checkout()` promotes the
  group inside the same transaction as the task's Complete save.
  `ImageSource::assertLandable()` runs before the commit: the node must be
  valid, enabled and a master, or FOS gets an error and retries with the upload
  still in `dev/<mac>`. A `_moveUpload` failure reverts the flag with a
  conditional update before the task is restored. The revert gives the
  previous group the flag as 2, not 1, and a failed generation save also
  leaves 2. That group then stays the source until the next capture of the
  image, and the primary group does not copy the image out to the other groups
  until then. A 1 could hand back over a folder whose upload never moved. The promote writes the flag
  as 2 (landing) in that transaction. The task is then Complete, but the
  upload moves into the image folder and the generation goes up only later,
  in `_moveUpload`. In that window nothing is pending and the generation is
  unchanged, so a hand-back (D6) would look safe and then the primary master
  would overwrite the new capture. After the rename and the generation save,
  `ImageSource::landed()` turns the 2 into 1 with a conditional update, only
  if the row is still 2.
- **D5. The replicator re-checks.** A group that is not the source stops its
  running group-pass transfer for that image. A target with a pending capture
  gets no push, and a running transfer into it stops. `pushAllowed()` is read
  again right before each delete and each transfer start.
- **D6. The branch is a temporary sender.** While a non-primary group holds
  the newest copy, its master pushes the image only to the primary group's
  master. The branch uplink carries one copy. When a cycle finds the primary
  master's copy confirmed equal for every file (a whole-file SHA-256, no
  unconfirmed, missing or extra file, no transfer running), the master calls
  `ImageSource::handBack()`. That is one conditional UPDATE. It clears the flag
  only if the flag is still on that group and is 1 (landed, not 2), the image
  generation is the one compared, and no capture is pending. The "extra file"
  rule holds after the replicator deletes a file that only the target has: that
  cycle is not "in sync", and the compare of a missing file never reads two
  missing sizes and two missing hashes as equal. Any doubt keeps the branch as
  the source. The next cycle, the primary master is the source and fans out as
  before.
- **D7. One capture per image.** `Host::createImagePackage()` and the group
  capture arm refuse a second capture task for an image, with the host that
  holds the first. A capture of one image by two hosts would write two uploads
  into one folder.
- **D8. Other writers of the image folder follow the flag.** The manifest
  builder (`ImageVerify`) and the size scan (`ImageSize`) run on the source
  group's master. An archive restore accepts an archive on a master of any of
  the image's groups, and a restore into another group flags that group. A
  remote pull flags the group where it lands. Both write the flag as 1 at
  once, because their files are already in place.

## Consequences

- With no flag, the source is the primary group and every service log is
  unchanged. `tests/service-daemon-transcript.test.php` pins this.
- A site that has no master node online sends the capture to the primary
  group, as before.
- The UI shows the group that holds the newest copy next to the primary group.

## Known gaps

- **A push already running.** A push into group X can start before a capture
  into X boots. If the capture lands within one replicator sleep, that push can
  write old files into the new folder. D5 kills it from the next cycle on, and
  the next pass repairs the folder from the source. The window is one cycle.
- **A capture into a group the image lacks** is not replicated. The run is
  marked PARTIAL so the admin sees it.
- **A crash between the commit and the move.** If the server stops after the
  task is saved Complete and before `landed()` runs, the flag stays at 2. The
  branch stays the source and never hands back until the next capture sets the
  flag again. That is the safe direction: the primary group is not overwritten,
  and the branch keeps sending its copy to the primary master.
- **The hand-back needs a confirmed hash.** A file the replicator cannot hash
  (too large for the whole-file compare) keeps the branch as the source until
  an admin acts.
