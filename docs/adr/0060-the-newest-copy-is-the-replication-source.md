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
- **D3. A pending capture is derived.** No stored state. A capture task for
  the image in a queued, checked-in or in-progress state, whose member node is
  in group X, means a capture is pending into X. The capture types are CAPTURE,
  CAPTURE_DEBUG and each custom type with `type=up`.
  The key is the node, not `task.storagegroupID`. It stops only pushes into X
  for that image. A cancel, a failure, a timeout or a delete lifts it.
- **D4. Landing is one transaction.** `TaskQueue::checkout()` promotes the
  group inside the same transaction as the task's Complete save.
  `ImageSource::assertLandable()` runs before the commit: the node must be
  valid, enabled and a master, or FOS gets an error and retries with the upload
  still in `dev/<mac>`. A `_moveUpload` failure reverts the flag with a
  conditional update before the task is restored. The revert gives the
  previous group the flag it had (1 stays 1, 2 stays 2), and a failed
  generation save leaves 2. A 2 stays the source until the next capture or
  until an admin settles it (see Known gaps, a stuck landing). A 1 could hand
  back over a folder whose upload never moved, which is why the 2 never turns
  into 1 by itself. The promote writes the flag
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
- **D6a. A branch master that is a storage node.** A storage node writes nothing
  to the database (ADR 0062), and no node key gets the right to move the source.
  The main server decides, in `ImageSource::handBackVerified()`, before the push
  of each of its replicator cycles. It reads the verification rows. A generation
  has one manifest, and nothing replaces it. Two copies that are Verified at the
  same generation match the same manifest, so they are equal. The conditional
  UPDATE has the conditions of D6 and these: the generation is not 0, the target
  is still the primary group, and every enabled master of the branch group and
  of the primary group is Verified at the current generation, after the copy
  landed, with no check due. The rejected option was a node report that asks for
  the hand-back: a node could then move the source with its own word.
- **D6b. A group with two enabled masters (#4582).** FOG refuses a second
  master, but an older server can have one. FOG does not know which master holds
  the newest copy, so it does not guess. When the source group or the target
  group has two, a node that lacks the item gets it, a different copy is never
  replaced, and D6 and D6a do not hand the source back. This holds for images,
  snapins and sync paths. While the source group has two, Image Verify records
  no new manifest, because an old copy could then read as Verified. When one
  master is left, it records the manifest, and replication continues as above.
  With `IMAGEVERIFYREPAIR` on, a master sends only a verified copy, so a node
  that lacks a new capture waits too. The log line names the cause. A copy that
  stopped never goes on: the part stays until one master is left. A part and a
  capture that just landed look the same. Before a copy starts, the replicator
  asks for a pending capture, then takes the landing locks of the image for a
  moment, then reads the generation again. A checkout holds these locks from
  before its task is complete until the new generation is saved, so one of the
  three stops the copy.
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
  the next pass repairs the folder from the source. The window is one cycle. In
  a group with two masters (D6b) no pass repairs the folder until one master is
  left.
- **A capture into a group the image lacks** is not replicated. The run is
  marked PARTIAL so the admin sees it.
- **A landing that never confirms is a stuck landing.** A crash between the
  commit and `landed()`, a failed generation save, and a `revert()` of a 2 each
  leave the flag at 2. The branch stays the source and never hands back, so the
  image is not copied to the other groups. That is the safe direction: the
  primary group is not overwritten. It is not silent. `igaNewestSince` holds
  the database time `promote()` wrote the 2. A 2 older than
  `ImageSource::STUCK_AFTER_MINUTES` (15) with no capture pending is stuck: a
  checkout's move runs in one HTTP request, so no move runs that long.
  `revert()` writes the previous group back with the flag it had (a 1 stays 1).
  - **The warning.** Each replicator cycle, the master of the stuck group logs
    that the capture never confirmed landing, that the group stays the only
    sender, and where to act. Behavior does not change: the pass still sends to
    the primary master only.
  - **The display.** The image page (info card and Storage Groups badge) and the
    Storage Sync Images "Newest Copy" column add "(landing not confirmed)".
  - **The two actions.** On the image's Storage Groups tab, only while stuck,
    behind a confirmation each, both gated by `image.edit` and audited.
    Confirm branch copy turns the 2 into 1: the primary group's copy is
    replaced by it, then the branch hands back. The confirmed copy gets a new
    generation, because the stuck one may have the generation of the old files.
    Use primary copy clears the
    flag: the branch copy is replaced by the primary copy. Each is one
    conditional UPDATE that changes nothing if the landing stopped being stuck.
- **The hand-back needs a confirmed hash.** A file the replicator cannot hash
  (too large for the whole-file compare) keeps the branch as the source until
  an admin acts.
- **A storage node branch needs Image Verify.** With FOGImageVerify off, or not
  running on one of the two masters, nothing confirms the copies. The branch
  stays the source and the other groups do not get the image. The replicator log
  of the branch says what the primary group waits for.
